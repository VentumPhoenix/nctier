<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\EventLog;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectRow;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Db\RunRepository;
use OCA\NcTier\Store\RemoteStore;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Moves unreferenced objects to the remote trash and purges old trash
 * (design §9.3, §9.4). Only ever acts on the result of a complete sweep and
 * refuses to run while anything is in doubt.
 */
class GarbageCollector {
	private const BATCH = 200;
	private const STALE_UPLOAD_AGE = 86400;

	public function __construct(
		private readonly Settings $settings,
		private readonly StoreProvider $stores,
		private readonly StoreIdentity $identity,
		private readonly InstanceHeartbeat $heartbeat,
		private readonly ObjectRepository $objects,
		private readonly FileIndex $index,
		private readonly RunRepository $runs,
		private readonly EventLog $events,
		private readonly FaultInjector $faults,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Run after the given sweep, which must be complete. The caller holds the sweep lease.
	 */
	public function collect(SweepReport $sweep, bool $dryRun = false): GcReport {
		$storeId = $this->settings->storeId();
		if ($storeId === null) {
			return GcReport::notRun('the store has not been initialised');
		}
		if ($this->settings->readOnlyStore()) {
			return GcReport::notRun('the store is configured read-only');
		}
		$store = $this->stores->store();
		try {
			$store->ping();
			$this->identity->assertMatches($store);
		} catch (\Throwable $e) {
			return GcReport::notRun('store not usable: ' . $e->getMessage());
		}

		$report = new GcReport();
		$report->dryRun = $dryRun;
		// Bringing an object back from the remote trash is never a deletion:
		// it happens whatever stops deletions, also with "never delete".
		if (!$dryRun) {
			$this->recoverInterruptedTrashing($store, $storeId, $report);
			$this->restoreFlagged($store, $storeId, $report);
		}

		$suspended = $this->suspension($sweep, $storeId);
		if ($suspended === null) {
			try {
				$suspended = $this->heartbeat->conflict($store);
			} catch (\Throwable $e) {
				$suspended = 'store not usable: ' . $e->getMessage();
			}
			if ($suspended !== null) {
				$this->logger->critical($suspended, ['app' => 'nctier']);
			}
		}
		if ($suspended !== null) {
			$this->logger->warning('Garbage collection suspended: {reason}', ['app' => 'nctier', 'reason' => $suspended]);
			$report->notRun = $suspended;
			return $report;
		}
		if (!$dryRun) {
			$this->heartbeat->beat($store);
		}
		$policy = new GcPolicy($this->settings->gcRetentionDays() * 86400, $this->settings->remoteTrashDays() * 86400);
		$this->trashUnreferenced($store, $storeId, $sweep, $policy, $dryRun, $report);
		$this->purgeTrash($store, $storeId, $policy, $dryRun, $report);
		if (!$dryRun) {
			$this->removeStaleUploads($store, $storeId, $report);
		}
		return $report;
	}

	/**
	 * Restore objects that are referenced again (design §9.4).
	 */
	public function restoreFlagged(RemoteStore $store, string $storeId, GcReport $report): void {
		foreach ($this->objects->findNeedingRestore($storeId, 1000) as $object) {
			if ($object->state === ObjectState::PRESENT) {
				$this->objects->markRestored($object->id, $this->time->getTime());
				continue;
			}
			if ($object->state === ObjectState::DELETED) {
				$this->logger->critical('Object {key} is referenced by a placeholder but was already purged from the store', ['app' => 'nctier', 'key' => $object->objectKey]);
				$report->errors[] = 'referenced object ' . $object->objectKey . ' was purged';
				continue;
			}
			if ($object->trashDay === null) {
				$report->errors[] = 'cannot restore ' . $object->objectKey . ': trash day unknown';
				continue;
			}
			try {
				$store->restoreFromTrash($object->objectKey, $object->trashDay);
				$this->objects->markRestored($object->id, $this->time->getTime());
				$this->events->add('restored-from-trash', null, $object->id, [], $this->time->getTime());
				$this->logger->warning('Restored object {key} from remote trash because a placeholder still references it', ['app' => 'nctier', 'key' => $object->objectKey]);
				$report->restored++;
			} catch (\Throwable $e) {
				$report->errors[] = 'cannot restore ' . $object->objectKey . ': ' . $e->getMessage();
			}
		}
	}

	/**
	 * A collection that stopped between marking an object as being trashed
	 * and recording it as trashed (a crash, a timeout) left it in between.
	 * Collections never overlap (the caller holds the sweep lease), so every
	 * such object is left over, and where it is tells what happened: still
	 * among the objects, the move never took place; otherwise it is in the
	 * remote trash of the day recorded when trashing began.
	 */
	private function recoverInterruptedTrashing(RemoteStore $store, string $storeId, GcReport $report): void {
		foreach ($this->objects->iterateStore($storeId, ObjectState::TRASHING) as $object) {
			try {
				$present = $store->stat($object->objectKey) !== null;
				if ($present) {
					$this->objects->abortTrashing($object->id);
					if ($object->trashDay !== null) {
						// S3 trashes by copy and delete: a copy may be left in the trash.
						try {
							$store->purgeTrashed($object->objectKey, $object->trashDay);
						} catch (\Throwable) {
							// Usually nothing is there.
						}
					}
				} elseif ($object->trashDay !== null) {
					$this->objects->finishTrashing($object->id, $object->trashDay, $this->time->getTime());
				} else {
					// Left by a version that recorded the day only at the end.
					$report->errors[] = 'trashing of ' . $object->objectKey . ' was interrupted; it is in trash/<day>/ on the store';
					continue;
				}
				$this->logger->warning('Garbage collection had stopped while trashing object {key}; it is {state} now', [
					'app' => 'nctier', 'key' => $object->objectKey, 'state' => $present ? 'present' : 'trashed',
				]);
			} catch (\Throwable $e) {
				$report->errors[] = 'cannot check the interrupted trashing of ' . $object->objectKey . ': ' . $e->getMessage();
			}
		}
	}

	private function trashUnreferenced(RemoteStore $store, string $storeId, SweepReport $sweep, GcPolicy $policy, bool $dryRun, GcReport $report): void {
		$unreferencedBefore = $sweep->startedAt - $this->settings->gcRetentionDays() * 86400;
		$day = gmdate('Y-m-d', $this->time->getTime());
		$after = 0;
		while (($candidates = $this->objects->findTrashCandidates($storeId, $sweep->runId, $unreferencedBefore, $after, self::BATCH)) !== []) {
			foreach ($candidates as $object) {
				$after = $object->id;
				$hasRows = $this->index->countReferencingRows($object->id) > 0;
				if (!$policy->mayTrash($object, $sweep->runId, $sweep->startedAt, $hasRows)) {
					continue;
				}
				if ($dryRun) {
					$report->trashed++;
					$report->trashedBytes += $object->size;
					continue;
				}
				$this->trashOne($store, $object, $sweep, $unreferencedBefore, $day, $report);
			}
		}
	}

	private function trashOne(RemoteStore $store, ObjectRow $object, SweepReport $sweep, int $unreferencedBefore, string $day, GcReport $report): void {
		$this->faults->point('gc.candidate');
		if (!$this->objects->beginTrashing($object, $sweep->runId, $unreferencedBefore, $day)) {
			return; // referenced again in the meantime
		}
		if ($this->index->countReferencingRows($object->id) > 0) {
			$this->objects->abortTrashing($object->id);
			return;
		}
		try {
			$this->faults->point('gc.before_trash');
			$store->moveToTrash($object->objectKey, $day);
		} catch (\Throwable $e) {
			$this->objects->abortTrashing($object->id);
			$report->errors[] = 'cannot trash ' . $object->objectKey . ': ' . $e->getMessage();
			return;
		}
		$this->faults->point('gc.trashed');
		$this->objects->finishTrashing($object->id, $day, $this->time->getTime());
		$this->events->add('trashed', $object->originFileId, $object->id, ['day' => $day, 'size' => $object->size], $this->time->getTime());
		$report->trashed++;
		$report->trashedBytes += $object->size;

		// A copy-on-write copy may have referenced it while it was being moved.
		$after = $this->objects->find($object->id);
		if ($after !== null && $after->needsRestore) {
			$this->restoreFlagged($store, $object->storeId, $report);
		}
	}

	private function purgeTrash(RemoteStore $store, string $storeId, GcPolicy $policy, bool $dryRun, GcReport $report): void {
		$trashedBefore = $this->time->getTime() - $this->settings->remoteTrashDays() * 86400;
		$after = 0;
		while (($rows = $this->objects->findTrashedBefore($storeId, $trashedBefore, $after, self::BATCH)) !== []) {
			foreach ($rows as $object) {
				$after = $object->id;
				if (!$policy->mayPurge($object, $this->time->getTime()) || $object->trashDay === null) {
					continue;
				}
				if ($dryRun) {
					$report->purged++;
					continue;
				}
				// Re-read right before deleting: a placeholder may have turned up.
				$current = $this->objects->find($object->id);
				if ($current === null || $current->needsRestore || $current->state !== ObjectState::TRASHED) {
					continue;
				}
				try {
					$store->purgeTrashed($object->objectKey, $object->trashDay);
				} catch (\Throwable $e) {
					$report->errors[] = 'cannot purge ' . $object->objectKey . ': ' . $e->getMessage();
					continue;
				}
				$this->objects->markPurged($object->id);
				$this->events->add('purged', $object->originFileId, $object->id, [], $this->time->getTime());
				$report->purged++;
			}
		}
	}

	private function removeStaleUploads(RemoteStore $store, string $storeId, GcReport $report): void {
		foreach ($this->objects->findStaleUploads($storeId, $this->time->getTime() - self::STALE_UPLOAD_AGE, 500) as $object) {
			// Never became present, so no placeholder can reference it (design §7.2).
			try {
				$store->deleteUnreferenced($object->objectKey);
				$this->objects->markUploadDiscarded($object->id);
				$report->staleUploadsRemoved++;
			} catch (\Throwable $e) {
				$report->errors[] = 'cannot remove stale upload ' . $object->objectKey . ': ' . $e->getMessage();
			}
		}
		try {
			$report->temporaryRemoved = $store->cleanupTemporary(self::STALE_UPLOAD_AGE);
		} catch (\Throwable $e) {
			$report->errors[] = 'cannot clean temporary uploads: ' . $e->getMessage();
		}
	}

	/**
	 * Every reason not to delete anything (design §9.3).
	 */
	private function suspension(SweepReport $sweep, string $storeId): ?string {
		if ($this->settings->neverDelete()) {
			return 'deleting from the store is disabled ("never delete")';
		}
		if (!$sweep->isComplete()) {
			return 'the sweep was not complete' . ($sweep->errorSummary() === null ? '' : ': ' . $sweep->errorSummary());
		}
		$latest = $this->runs->last(SweepService::KIND);
		if ($latest === null || $latest->id !== $sweep->runId || $latest->status !== RunRepository::STATUS_COMPLETE) {
			return 'a newer sweep exists or this sweep is not recorded as complete';
		}
		$missing = $this->objects->countInState($storeId, ObjectState::MISSING);
		if ($missing > 0) {
			return $missing . ' objects are missing from the store (see occ nctier:audit)';
		}
		return null;
	}
}

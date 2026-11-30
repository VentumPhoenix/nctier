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
use OCA\NcTier\Store\VerificationFailedException;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Compares the store with the database (design §9.5). Objects that should be
 * there but are not are marked missing, which suspends garbage collection
 * and tiering. Objects the database does not know are reported, never
 * deleted.
 */
class AuditService {
	public const KIND = 'audit';
	private const AFFECTED_FILES = 10;

	public function __construct(
		private readonly Settings $settings,
		private readonly StoreProvider $stores,
		private readonly StoreIdentity $identity,
		private readonly ObjectRepository $objects,
		private readonly FileIndex $index,
		private readonly RunRepository $runs,
		private readonly JobLock $locks,
		private readonly EventLog $events,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	public function audit(): AuditReport {
		$storeId = $this->settings->storeId();
		if ($storeId === null) {
			return AuditReport::notRun('the store has not been initialised');
		}
		$runId = $this->runs->start(self::KIND, bin2hex(random_bytes(8)), $this->time->getTime());
		$report = new AuditReport();
		try {
			$store = $this->stores->store();
			$store->ping();
			$this->identity->assertMatches($store);

			$remote = [];
			foreach ($store->iterateObjects() as $stat) {
				$remote[$stat->key] = $stat->size;
			}
			$report->remoteObjects = count($remote);

			$justMarked = [];
			foreach ($this->objects->iterateStore($storeId, ObjectState::PRESENT) as $object) {
				$report->checked++;
				$size = $remote[$object->objectKey] ?? null;
				unset($remote[$object->objectKey]);
				if ($size === $object->size) {
					continue;
				}
				$this->objects->markMissing($object->id);
				$justMarked[$object->id] = true;
				$problem = $size === null ? 'missing' : sprintf('%d bytes instead of %d', $size, $object->size);
				$report->problems[] = $object->objectKey . ': ' . $problem;
				$report->affectedFiles[$object->objectKey] = $this->index->describeFilesOf($object->id, self::AFFECTED_FILES);
				$this->logger->critical('Audit: remote object {key} is {problem}', ['app' => 'nctier', 'key' => $object->objectKey, 'problem' => $problem]);
			}
			$deep = $store->capabilities()->remoteHash;
			foreach ($this->objects->iterateStore($storeId, ObjectState::MISSING) as $object) {
				if (isset($justMarked[$object->id])) {
					continue;
				}
				$size = $remote[$object->objectKey] ?? null;
				unset($remote[$object->objectKey]);
				$problem = $size === $object->size ? $this->intactProblem($store, $object, $deep) : 'still missing';
				if ($problem === null) {
					$this->objects->markFoundAgain($object->id);
					$report->foundAgain++;
				} else {
					$report->problems[] = $object->objectKey . ': ' . $problem;
					$report->affectedFiles[$object->objectKey] = $this->index->describeFilesOf($object->id, self::AFFECTED_FILES);
				}
			}
			// Known too: an upload in progress, and an object that a collection
			// was trashing when it stopped (the next collection settles it).
			foreach ([ObjectState::UPLOADING, ObjectState::TRASHING] as $state) {
				foreach ($this->objects->iterateStore($storeId, $state) as $object) {
					unset($remote[$object->objectKey]);
				}
			}
			$report->unknownObjects = count($remote);
			$report->unknownSample = array_slice(array_keys($remote), 0, 20);
			$this->runs->finish($runId, $report->problems === [] ? RunRepository::STATUS_COMPLETE : RunRepository::STATUS_INCOMPLETE,
				$report->toArray(), null, $this->time->getTime());
		} catch (\Throwable $e) {
			$report->problems[] = 'audit aborted: ' . $e->getMessage();
			$this->runs->finish($runId, RunRepository::STATUS_FAILED, $report->toArray(), $e->getMessage(), $this->time->getTime());
		}
		return $report;
	}

	/**
	 * A missing object that reappears with the right size counts as found
	 * only if it passes the same check as before an eviction: an object
	 * marked missing because its content was wrong must not come back just
	 * because its size is right.
	 */
	private function intactProblem(RemoteStore $store, ObjectRow $object, bool $deep): ?string {
		try {
			$store->verify($object->objectKey, $object->size, $object->sha256, $object->md5, $deep);
			return null;
		} catch (VerificationFailedException $e) {
			$this->logger->critical('Audit: remote object {key} is back but damaged: {message}', ['app' => 'nctier', 'key' => $object->objectKey, 'message' => $e->getMessage()]);
			return 'present but damaged (' . $e->getMessage() . ')';
		}
	}

	/**
	 * Give up on objects that are lost for good, once nothing refers to them
	 * any more, so that garbage collection and tiering can resume.
	 *
	 * This deletes nothing; it only stops waiting for data that will not come
	 * back. The evidence required is the same as for garbage collection
	 * (design §9.3): the latest sweep is complete and found no placeholder for
	 * the object, no index row names it, and no reference was created since
	 * that sweep started.
	 *
	 * @return array{notRun: ?string, forgotten: list<string>, kept: array<string, string>}
	 */
	public function forgetLost(): array {
		$result = ['notRun' => null, 'forgotten' => [], 'kept' => []];
		$storeId = $this->settings->storeId();
		if ($storeId === null) {
			$result['notRun'] = 'the store has not been initialised';
			return $result;
		}
		// No sweep may start in between: its evidence is what this relies on.
		if (!$this->locks->acquire(SweepService::LEASE, 600)) {
			$result['notRun'] = 'a sweep or garbage collection is running';
			return $result;
		}
		try {
			$sweep = $this->runs->last(SweepService::KIND);
			if ($sweep === null || $sweep->status !== RunRepository::STATUS_COMPLETE) {
				$result['notRun'] = 'the latest sweep is not complete; run occ nctier:sweep first';
				return $result;
			}
			foreach ($this->objects->iterateStore($storeId, ObjectState::MISSING) as $object) {
				$key = $object->objectKey;
				if ($object->lastSeenSweep >= $sweep->id) {
					$result['kept'][$key] = 'the latest sweep found a placeholder for it (in a user folder, trash bin or version)';
					continue;
				}
				$files = $this->index->describeFilesOf($object->id, 3);
				if ($files !== []) {
					$result['kept'][$key] = 'still referred to by ' . implode(', ', $files);
					continue;
				}
				if ($object->lastRefAt >= $sweep->startedAt) {
					$result['kept'][$key] = 'referred to since the latest sweep started; sweep again';
					continue;
				}
				if (!$this->objects->forgetLost($object->id, $sweep->id, $sweep->startedAt)) {
					$result['kept'][$key] = 'changed meanwhile';
					continue;
				}
				$result['forgotten'][] = $key;
				$this->events->add('forget-lost', null, $object->id, ['key' => $key, 'sweep' => $sweep->id], $this->time->getTime());
				$this->logger->warning('Gave up on lost remote object {key}; nothing refers to it any more', ['app' => 'nctier', 'key' => $key]);
			}
		} finally {
			$this->locks->release(SweepService::LEASE);
		}
		return $result;
	}
}

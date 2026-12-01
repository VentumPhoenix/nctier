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
use OCA\NcTier\Store\ObjectStat;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\StoreException;
use OCA\NcTier\Store\StoreUnavailableException;
use OCA\NcTier\Store\VerificationFailedException;
use OCA\NcTier\Stream\HashingReader;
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
	/**
	 * Content checks per audit where the store hashes an object without
	 * sending it: at most this much, the longest unchecked first, so every
	 * object is checked in turn.
	 */
	private const CONTENT_CHECK_BYTES = 20 * 1024 * 1024 * 1024;
	private const CONTENT_CHECK_OBJECTS = 2000;
	/**
	 * Objects the listing does not show that are asked for one by one before
	 * they count as missing. More are missing only when much is lost, and
	 * asking for each would only make the audit take hours to say so.
	 */
	private const ASK_AGAIN = 1000;

	public function __construct(
		private readonly Settings $settings,
		private readonly StoreProvider $stores,
		private readonly StoreIdentity $identity,
		private readonly ObjectRepository $objects,
		private readonly FileIndex $index,
		private readonly RunRepository $runs,
		private readonly JobLock $locks,
		private readonly EventLog $events,
		private readonly FaultInjector $faults,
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
				$remote[$stat->key] = $stat;
			}
			$report->remoteObjects = count($remote);
			$this->faults->point('audit.listed');

			$justMarked = [];
			$askAgain = self::ASK_AGAIN;
			foreach ($this->objects->iterateStore($storeId, ObjectState::PRESENT) as $object) {
				$report->checked++;
				$stat = $remote[$object->objectKey] ?? null;
				unset($remote[$object->objectKey]);
				// Uploaded while the store was being listed (nothing stops
				// tiering meanwhile), or left out by a listing that lags behind:
				// the store is asked for it directly before it counts as missing.
				if ($stat === null && $askAgain > 0) {
					$askAgain--;
					$stat = $store->stat($object->objectKey);
				}
				$problem = self::listedProblem($object, $stat);
				// Not if it is no longer present: collected meanwhile.
				if ($problem === null || !$this->objects->markMissing($object->id)) {
					continue;
				}
				$justMarked[$object->id] = true;
				$report->problems[] = $object->objectKey . ': ' . $problem;
				$report->affectedFiles[$object->objectKey] = $this->index->describeFilesOf($object->id, self::AFFECTED_FILES);
				$this->logger->critical('Audit: remote object {key} is {problem}', ['app' => 'nctier', 'key' => $object->objectKey, 'problem' => $problem]);
			}
			$deep = $store->capabilities()->remoteHash;
			foreach ($this->objects->iterateStore($storeId, ObjectState::MISSING) as $object) {
				if (isset($justMarked[$object->id])) {
					continue;
				}
				$stat = $remote[$object->objectKey] ?? null;
				unset($remote[$object->objectKey]);
				$problem = $stat !== null && self::listedProblem($object, $stat) === null ? $this->intactProblem($store, $object, $stat, $deep) : 'still missing';
				if ($problem === null) {
					$this->objects->markFoundAgain($object->id, $this->time->getTime());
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
			if ($deep) {
				$this->checkContent($store, $storeId, $report);
			}
			$this->runs->finish($runId, $report->problems === [] ? RunRepository::STATUS_COMPLETE : RunRepository::STATUS_INCOMPLETE,
				$report->toArray(), null, $this->time->getTime());
		} catch (\Throwable $e) {
			$report->problems[] = 'audit aborted: ' . $e->getMessage();
			$this->runs->finish($runId, RunRepository::STATUS_FAILED, $report->toArray(), $e->getMessage(), $this->time->getTime());
		}
		return $report;
	}

	/**
	 * What the listing of the store shows wrong with an object: missing, the
	 * wrong size, or, where the store lists an MD5 (S3 for objects uploaded
	 * in one part), other content. The latter costs nothing: S3 lists it.
	 */
	private static function listedProblem(ObjectRow $object, ?ObjectStat $stat): ?string {
		if ($stat === null) {
			return 'missing';
		}
		if ($stat->size !== $object->size) {
			return sprintf('%d bytes instead of %d', $stat->size, $object->size);
		}
		if (self::listsMd5($object, $stat) && !hash_equals(strtolower($object->md5), strtolower((string)$stat->etag))) {
			return 'other content (its MD5 differs)';
		}
		return null;
	}

	/**
	 * Whether the listing shows the MD5 of the object's content: S3 for an
	 * object uploaded in one part.
	 */
	private static function listsMd5(ObjectRow $object, ObjectStat $stat): bool {
		return $object->md5 !== '' && preg_match('/^[0-9a-f]{32}$/', strtolower((string)$stat->etag)) === 1;
	}

	/**
	 * A change of content that keeps the size only a hash shows. Where the
	 * store hashes objects without sending them, each audit checks some, the
	 * longest unchecked first (design §9.5).
	 */
	private function checkContent(RemoteStore $store, string $storeId, AuditReport $report): void {
		$bytes = 0;
		foreach ($this->objects->findLeastRecentlyVerified($storeId, self::CONTENT_CHECK_OBJECTS) as $object) {
			if ($bytes >= self::CONTENT_CHECK_BYTES) {
				break;
			}
			$bytes += $object->size;
			$this->faults->point('audit.content');
			try {
				$store->verify($object->objectKey, $object->size, $object->sha256, $object->md5, true);
			} catch (VerificationFailedException $e) {
				// Not if it is no longer present: collected meanwhile.
				if (!$this->objects->markMissing($object->id)) {
					continue;
				}
				$report->problems[] = $object->objectKey . ': ' . $e->getMessage();
				$report->affectedFiles[$object->objectKey] = $this->index->describeFilesOf($object->id, self::AFFECTED_FILES);
				$this->logger->critical('Audit: remote object {key} failed its content check: {message}', ['app' => 'nctier', 'key' => $object->objectKey, 'message' => $e->getMessage()]);
				continue;
			} catch (StoreUnavailableException $e) {
				throw $e;
			} catch (StoreException $e) {
				// Not hashed (a slow NAS, a file it cannot read just now): that
				// says nothing about the content. It comes first next time.
				$report->contentUnchecked++;
				$this->logger->warning('Audit: could not check the content of remote object {key}: {message}', ['app' => 'nctier', 'key' => $object->objectKey, 'message' => $e->getMessage()]);
				continue;
			}
			$this->objects->markVerified($object->id, $this->time->getTime());
			$report->contentChecked++;
		}
	}

	/**
	 * A missing object that reappears with the right size counts as found
	 * only if it passes the same check as before an eviction: an object
	 * marked missing because its content was wrong must not come back just
	 * because its size is right.
	 */
	private function intactProblem(RemoteStore $store, ObjectRow $object, ObjectStat $stat, bool $deep): ?string {
		try {
			$store->verify($object->objectKey, $object->size, $object->sha256, $object->md5, $deep);
			// Where the store neither hashes it nor lists its MD5 (SFTP without
			// a shell, S3 for an object uploaded in parts), only reading it back
			// shows the content, as for an upload there.
			if (!$deep && !self::listsMd5($object, $stat)) {
				$this->readBack($store, $object);
			}
			return null;
		} catch (VerificationFailedException $e) {
			$this->logger->critical('Audit: remote object {key} is back but damaged: {message}', ['app' => 'nctier', 'key' => $object->objectKey, 'message' => $e->getMessage()]);
			return 'present but damaged (' . $e->getMessage() . ')';
		} catch (StoreUnavailableException $e) {
			throw $e;
		} catch (StoreException $e) {
			// Back only once it is proven intact.
			return 'present, but not checked (' . $e->getMessage() . ')';
		}
	}

	/**
	 * @throws VerificationFailedException if the content differs
	 * @throws StoreException if it cannot be read (now)
	 */
	private function readBack(RemoteStore $store, ObjectRow $object): void {
		try {
			$stream = $store->rangeReader($object->objectKey)->openAt(0);
			try {
				$read = HashingReader::hashStream($stream);
			} finally {
				fclose($stream);
			}
		} catch (StoreException $e) {
			throw $e;
		} catch (\RuntimeException $e) {
			throw new StoreException('Could not read ' . $object->objectKey . ' back: ' . $e->getMessage(), 0, $e);
		}
		if ($read['size'] < $object->size) {
			throw new StoreException('Could not read all of ' . $object->objectKey . ' back');
		}
		if ($read['size'] !== $object->size || !hash_equals($object->sha256, $read['sha256'])) {
			throw new VerificationFailedException('Object ' . $object->objectKey . ' has other content (read back)');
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

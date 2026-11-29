<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\EventLog;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileRow;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Db\PinRepository;
use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\VerificationFailedException;
use OCA\NcTier\Stream\HashingReader;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * CACHED → COLD (design §7.2): replace a local file by a placeholder, after
 * proving again that the remote copy exists and the local file is unchanged.
 */
class EvictionService {
	public function __construct(
		private readonly PlaceholderProvider $placeholders,
		private readonly ObjectRepository $objects,
		private readonly FileIndex $index,
		private readonly FileResolver $resolver,
		private readonly PinRepository $pins,
		private readonly EventLog $events,
		private readonly FaultInjector $faults,
		private readonly ILockingProvider $lockingProvider,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	public function evict(FileRow $row, RemoteStore $store, string $storeId, int $settleSeconds, bool $deepVerify): Outcome {
		if ($row->state !== FileState::CACHED) {
			return Outcome::skipped('not cached');
		}
		$object = $this->objects->find($row->objectId);
		if ($object === null || $object->state !== ObjectState::PRESENT || $object->storeId !== $storeId) {
			$this->index->deleteIf($row->fileId, $row->objectId, FileState::CACHED);
			return Outcome::skipped('remote copy is not available; file is hot again');
		}
		$now = $this->time->getTime();
		if ($object->verifiedAt === null || $object->verifiedAt > $now - $settleSeconds) {
			return Outcome::skipped('upload has not settled yet');
		}
		$file = $this->resolver->resolve($row->fileId);
		if ($file === null) {
			return Outcome::skipped('file not found in a home folder');
		}
		if (!$file->wrapper->isDirectlyLocal()) {
			return Outcome::skipped('storage cannot hold placeholders');
		}

		// 1. The remote copy must still be there and correct.
		try {
			$store->verify($object->objectKey, $object->size, $object->sha256, $object->md5, $deepVerify);
		} catch (VerificationFailedException $e) {
			$this->index->deleteIf($row->fileId, $row->objectId, FileState::CACHED);
			$this->objects->markMissing($object->id);
			$this->events->add('remote-missing', $row->fileId, $object->id, ['message' => $e->getMessage()], $now);
			$this->logger->critical('Remote copy {key} of {path} failed verification before eviction: {message}', [
				'app' => 'nctier', 'key' => $object->objectKey, 'path' => $file->node->getPath(), 'message' => $e->getMessage(),
			]);
			return Outcome::failed('remote copy failed verification; file stays local');
		}
		$this->objects->markVerified($object->id, $this->time->getTime());

		$path = $file->internalPath;
		$physical = $file->physicalPath();
		$lockType = null;
		$temp = null;
		try {
			// 2. Shared lock: no Nextcloud writer can touch the file from here on.
			$file->wrapper->acquireLock($path, ILockingProvider::LOCK_SHARED, $this->lockingProvider);
			$lockType = ILockingProvider::LOCK_SHARED;

			// 3. Unchanged since it was uploaded or recalled?
			$stat = FileSwap::lstat($physical);
			if ($stat === null) {
				return Outcome::skipped('file disappeared');
			}
			try {
				$current = $this->placeholders->files()->readFromPath($physical);
			} catch (InvalidPlaceholderException $e) {
				return Outcome::failed('damaged placeholder: ' . $e->getMessage());
			}
			if ($current !== null) {
				// Already a placeholder (e.g. a crash after the rename last time).
				if ($current->objectKey === $object->objectKey) {
					$this->index->put($row->fileId, $object->id, FileState::COLD, $row->storageId, $stat['size'], $stat['mtime'], 0, null, $now);
					return Outcome::done(0, 'was already a placeholder');
				}
				$this->index->deleteIf($row->fileId, $row->objectId, FileState::CACHED);
				return Outcome::skipped('file is a placeholder for a different object');
			}
			if ($stat['size'] !== $row->localSize || $stat['mtime'] !== $row->localMtime || $stat['size'] !== $object->size) {
				$this->becameHot($row, 'size or mtime changed', $now);
				return Outcome::skipped('file changed since upload; it is hot again');
			}
			$hashes = $this->hashFile($physical);
			if ($hashes['size'] !== $object->size || !hash_equals($object->sha256, $hashes['sha256'])) {
				$this->becameHot($row, 'content changed', $now);
				return Outcome::skipped('file content changed since upload; it is hot again');
			}

			// 4. Build the complete placeholder next to the file.
			$placeholder = new Placeholder($storeId, $object->objectKey, $object->size, $object->sha256, $object->md5, $stat['mtime'], $now);
			$temp = $this->placeholders->files()->createTemp($physical, $placeholder, $stat['mtime'], $stat['mode']);
			$this->faults->point('evict.temp_created');

			// 5. Exclusive lock: fails if anybody is reading the file right now.
			try {
				$file->wrapper->changeLock($path, ILockingProvider::LOCK_EXCLUSIVE, $this->lockingProvider);
				$lockType = ILockingProvider::LOCK_EXCLUSIVE;
			} catch (LockedException) {
				return Outcome::busy('file is in use');
			}

			// A user may have kept the file local, or a folder above it, since
			// this run chose it (design §8.5): as late as possible.
			if ($this->pins->keepsLocalById($row->fileId)) {
				return Outcome::skipped('kept local by a user');
			}

			// 6. Atomic swap with post-check.
			$this->faults->point('evict.before_rename');
			FileSwap::replace($temp, $physical, $stat, fn () => $this->faults->point('evict.swapped'));
			$temp = null;
			$this->faults->point('evict.after_rename');

			// 7. Bookkeeping.
			$now = $this->time->getTime();
			$this->index->put($row->fileId, $object->id, FileState::COLD, $row->storageId, $stat['size'], $stat['mtime'], 0, null, $now);
			$this->objects->touchReference($placeholder, $now);
			$this->events->add('evicted', $row->fileId, $object->id, ['size' => $object->size], $now);
			return Outcome::done($object->size);
		} catch (LockedException) {
			return Outcome::busy('file is in use');
		} catch (ConcurrentModificationException $e) {
			$this->becameHot($row, $e->getMessage(), $now);
			return Outcome::busy($e->getMessage());
		} finally {
			if ($temp !== null) {
				@unlink($temp);
			}
			if ($lockType !== null) {
				$file->wrapper->releaseLock($path, $lockType, $this->lockingProvider);
			}
		}
	}

	private function becameHot(FileRow $row, string $why, int $now): void {
		$this->index->deleteIf($row->fileId, $row->objectId, FileState::CACHED);
		$this->events->add('became-hot', $row->fileId, $row->objectId, ['reason' => $why], $now);
	}

	/**
	 * @return array{sha256: string, md5: string, size: int}
	 */
	private function hashFile(string $physical): array {
		$handle = @fopen($physical, 'rb');
		if ($handle === false) {
			throw new \RuntimeException('Cannot read ' . $physical);
		}
		try {
			return HashingReader::hashStream($handle);
		} finally {
			fclose($handle);
		}
	}
}

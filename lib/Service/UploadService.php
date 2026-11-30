<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\EventLog;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\StoreUnavailableException;
use OCA\NcTier\Store\UploadSource;
use OCA\NcTier\Store\VerificationFailedException;
use OCA\NcTier\Stream\SourceChangedException;
use OCA\NcTier\Stream\Throttle;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IPreview;
use Psr\Log\LoggerInterface;

/**
 * HOT → CACHED (design §7.1): upload a verified copy. The local file is not
 * touched; eviction replaces it later, after the upload has settled.
 */
class UploadService {
	public function __construct(
		private readonly PlaceholderProvider $placeholders,
		private readonly ObjectRepository $objects,
		private readonly FileIndex $index,
		private readonly EventLog $events,
		private readonly FaultInjector $faults,
		private readonly IPreview $preview,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	public function upload(ResolvedFile $file, RemoteStore $store, string $storeId, ?Throttle $throttle, bool $ensurePreviews, int $minSize): Outcome {
		if (!$file->wrapper->isDirectlyLocal()) {
			return Outcome::skipped('storage cannot hold placeholders');
		}
		$fileId = $file->node->getId();
		if ($this->index->get($fileId) !== null) {
			return Outcome::skipped('already tiered');
		}
		$physical = $file->physicalPath();
		$before = FileSwap::lstat($physical);
		if ($before === null) {
			return Outcome::skipped('not a regular file');
		}
		if ($before['nlink'] !== 1) {
			return Outcome::skipped('file has hard links');
		}
		if ($before['size'] < $minSize) {
			return Outcome::skipped('too small');
		}
		if ($before['size'] !== $file->node->getSize() || $before['mtime'] !== $file->node->getMTime()) {
			return Outcome::skipped('file cache is out of sync with the disk');
		}
		try {
			$existing = $this->placeholders->files()->readFromPath($physical);
		} catch (InvalidPlaceholderException $e) {
			return Outcome::failed('damaged placeholder: ' . $e->getMessage());
		}
		if ($existing !== null) {
			if ($existing->storeId !== $storeId) {
				return Outcome::skipped('placeholder of another store');
			}
			// A cold file the index lost, e.g. after a database restore: index
			// it again instead of uploading anything (design §7.1 step 2).
			$now = $this->time->getTime();
			$object = $this->objects->touchReference($existing, $now);
			$this->index->put($fileId, $object->id, FileState::COLD, $file->storageId, $before['size'], $before['mtime'], 0, null, $now);
			return Outcome::skipped('already a placeholder; indexed again');
		}

		if ($ensurePreviews) {
			$this->ensurePreviews($file);
		}

		$now = $this->time->getTime();
		$key = ObjectPaths::newKey();
		$objectId = $this->objects->createUploading($storeId, $key, $before['size'], $fileId, $now);
		try {
			$this->faults->point('upload.before');
			$result = $store->upload($key, new UploadSource($physical, $before['size'], [
				'owner' => $file->owner,
				'path' => $file->node->getPath(),
				'fileid' => $fileId,
				'mtime' => $before['mtime'],
				'mimetype' => $file->node->getMimetype(),
				'uploaded' => gmdate('c', $now),
			], $throttle));
			$this->faults->point('upload.after');
		} catch (SourceChangedException $e) {
			$this->discard($store, $key, $objectId);
			return Outcome::busy('file changed during upload');
		} catch (VerificationFailedException $e) {
			$this->discard($store, $key, $objectId);
			$this->logger->error('Upload of {path} failed verification: {message}', ['app' => 'nctier', 'path' => $file->node->getPath(), 'message' => $e->getMessage()]);
			return Outcome::failed('remote verification failed: ' . $e->getMessage());
		} catch (\Throwable $e) {
			// An unreachable store would only time out once more; housekeeping
			// removes the upload once it is back (state "uploading").
			if (!$e instanceof StoreUnavailableException) {
				$this->discard($store, $key, $objectId);
			}
			throw $e;
		}

		$after = FileSwap::lstat($physical);
		if ($after === null || !FileSwap::sameFile($before, $after) || $result->size !== $before['size']) {
			$this->discard($store, $key, $objectId);
			return Outcome::busy('file changed during upload');
		}

		$now = $this->time->getTime();
		$this->objects->markPresent($objectId, $result->sha256, $result->md5, $now);
		// cached_at stays null: this file is cold by policy and is evicted as
		// soon as the upload has settled (a recalled file gets a cached_at).
		$this->index->put($fileId, $objectId, FileState::CACHED, $file->storageId, $before['size'], $before['mtime'], $before['ino'], null, $now);
		$this->events->add('uploaded', $fileId, $objectId, ['size' => $before['size'], 'verification' => $result->verification], $now);
		return Outcome::done($before['size']);
	}

	/**
	 * Remove an upload that was never referenced. Safe because keys are
	 * unique: nothing else can depend on this object.
	 */
	private function discard(RemoteStore $store, string $key, int $objectId): void {
		try {
			$store->deleteUnreferenced($key);
			$this->objects->markUploadDiscarded($objectId);
		} catch (\Throwable $e) {
			// Stays in state "uploading"; housekeeping removes it later.
			$this->logger->warning('Could not remove abandoned upload {key}', ['app' => 'nctier', 'key' => $key, 'exception' => $e]);
		}
	}

	private function ensurePreviews(ResolvedFile $file): void {
		try {
			if (!$this->preview->isAvailable($file->node)) {
				return;
			}
			$this->preview->getPreview($file->node, 256, 256, true);
			$this->preview->getPreview($file->node, 1024, 1024);
		} catch (\Throwable $e) {
			$this->logger->info('No preview for {path}: {message}', ['app' => 'nctier', 'path' => $file->node->getPath(), 'message' => $e->getMessage()]);
		}
	}
}

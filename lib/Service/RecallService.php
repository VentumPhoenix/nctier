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
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Storage\TieringWrapper;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\StoreException;
use OCA\NcTier\Store\StoreUnavailableException;
use OCA\NcTier\Store\VerificationFailedException;
use OCA\NcTier\Stream\ContentMismatchException;
use OCA\NcTier\Stream\HashingReader;
use OCA\NcTier\Stream\ObjectReadStream;
use OCA\NcTier\Stream\Throttle;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * COLD → CACHED (design §7.3): download, verify, then atomically replace the
 * placeholder with the real content.
 */
class RecallService {
	public function __construct(
		private readonly PlaceholderProvider $placeholders,
		private readonly StoreProvider $stores,
		private readonly ObjectRepository $objects,
		private readonly FileIndex $index,
		private readonly RecallQueue $queue,
		private readonly FileResolver $resolver,
		private readonly EventLog $events,
		private readonly DamagedObjects $damaged,
		private readonly Settings $settings,
		private readonly FaultInjector $faults,
		private readonly ILockingProvider $lockingProvider,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Bring one file back, typically from the recall queue or `occ nctier:recall`.
	 */
	public function recallFile(int $fileId, bool $respectCacheBudget): Outcome {
		$file = $this->resolver->locate($fileId);
		if ($file === null) {
			return Outcome::skipped('file not found');
		}
		try {
			$placeholder = $file->wrapper->probe($file->path);
		} catch (InvalidPlaceholderException $e) {
			return Outcome::failed('damaged placeholder: ' . $e->getMessage());
		}
		if ($placeholder === null) {
			return Outcome::skipped('not a cold file');
		}
		if ($respectCacheBudget && !$this->fitsCacheBudget($placeholder->size)) {
			return Outcome::skipped('local cache budget exhausted');
		}
		try {
			$this->recallInPlace($file->wrapper, $file->path, $placeholder, true);
		} catch (LockedException) {
			return Outcome::busy('file is in use');
		} catch (ConcurrentModificationException $e) {
			return Outcome::busy($e->getMessage());
		} catch (StoreUnavailableException $e) {
			return Outcome::failed('cold storage unreachable: ' . $e->getMessage());
		} catch (VerificationFailedException $e) {
			$this->logger->critical('Recall of {path} refused: {message}', ['app' => 'nctier', 'path' => $file->name, 'message' => $e->getMessage()]);
			return Outcome::failed('remote copy failed verification: ' . $e->getMessage());
		} catch (\Throwable $e) {
			$this->logger->error('Recall of {path} failed', ['app' => 'nctier', 'path' => $file->name, 'exception' => $e]);
			return Outcome::failed($e->getMessage());
		}
		return Outcome::done($placeholder->size);
	}

	/**
	 * Replace the placeholder at $path with its content.
	 *
	 * With $takeLock = false the caller must already hold Nextcloud's lock on
	 * the file (as View does during fopen) or accept that only the stat/header
	 * re-check and the post-rename check protect against concurrent writers.
	 *
	 * @throws \Throwable on any failure; the placeholder is then untouched
	 */
	public function recallInPlace(TieringWrapper $wrapper, string $path, Placeholder $expected, bool $takeLock): bool {
		$physical = $wrapper->physicalPath($path);
		$before = FileSwap::lstat($physical);
		if ($before === null || $before['size'] !== $expected->size) {
			throw new ConcurrentModificationException('The placeholder at ' . $path . ' changed');
		}
		$this->assertFreeSpace($physical, $expected->size);
		if ($this->stores->isMarkedDown()) {
			throw new StoreUnavailableException('Cold storage is offline: ' . $this->stores->downReason());
		}
		$store = $this->stores->storeFor($expected);

		$temp = $this->download($store, $expected, $path, $physical, $before['mode'], $before['mtime']);
		$locked = false;
		try {
			$this->faults->point('recall.downloaded');
			if ($takeLock) {
				$wrapper->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE, $this->lockingProvider);
				$locked = true;
			}
			$current = $this->placeholders->files()->readFromPath($physical);
			if ($current === null || !$current->sameObjectAs($expected)) {
				throw new ConcurrentModificationException('The placeholder at ' . $path . ' was replaced meanwhile');
			}
			FileSwap::replace($temp, $physical, $before);
			$this->faults->point('recall.after_rename');
		} catch (\Throwable $e) {
			@unlink($temp);
			throw $e;
		} finally {
			if ($locked) {
				$wrapper->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE, $this->lockingProvider);
			}
		}

		$this->recordCached($wrapper, $path, $expected, $physical);
		return true;
	}

	/**
	 * Download into a temporary file next to the placeholder and verify it on disk.
	 */
	private function download(RemoteStore $store, Placeholder $placeholder, string $path, string $physical, int $mode, int $mtime): string {
		$temp = PlaceholderFile::tempPathFor($physical);
		$out = @fopen($temp, 'xb');
		if ($out === false) {
			throw new \RuntimeException('Cannot create ' . $temp);
		}
		$error = null;
		try {
			$in = ObjectReadStream::open(
				$store->rangeReader($placeholder->objectKey),
				$placeholder->size,
				$placeholder->sha256,
				static function (string $message, ?\Throwable $previous) use (&$error): void {
					$error = $previous ?? new \RuntimeException($message);
				},
			);
			$throttle = new Throttle($this->settings->downloadLimitBytesPerSecond());
			$copied = 0;
			try {
				while (!feof($in)) {
					$chunk = @fread($in, 1048576);
					if ($chunk === false || $chunk === '') {
						break;
					}
					if (fwrite($out, $chunk) !== strlen($chunk)) {
						throw new \RuntimeException('Short write to ' . $temp . ' (disk full?)');
					}
					$copied += strlen($chunk);
					$throttle->consume(strlen($chunk));
				}
			} finally {
				fclose($in);
			}
			if ($error instanceof StoreUnavailableException) {
				$this->stores->markDown($error->getMessage());
				throw $error;
			}
			if ($error instanceof ContentMismatchException) {
				$this->damaged->report($placeholder, $path, $error->getMessage());
			}
			if ($copied !== $placeholder->size) {
				// Only a hash that differs proves damage. A timeout or a dropped
				// connection is a failure like any other, tried again later.
				if ($error instanceof ContentMismatchException) {
					throw new VerificationFailedException('Download of ' . $placeholder->objectKey . ' did not verify: ' . $error->getMessage());
				}
				throw new StoreException('Download of ' . $placeholder->objectKey . ' failed' . ($error === null ? '' : ': ' . $error->getMessage()));
			}
			if (!fflush($out) || !fsync($out)) {
				throw new \RuntimeException('Cannot flush ' . $temp);
			}
		} catch (\Throwable $e) {
			fclose($out);
			@unlink($temp);
			throw $e;
		}
		fclose($out);

		// Verify what actually landed on the local disk.
		$check = @fopen($temp, 'rb');
		$hashes = $check === false ? null : HashingReader::hashStream($check);
		if ($check !== false) {
			fclose($check);
		}
		if ($hashes === null || $hashes['size'] !== $placeholder->size || !hash_equals($placeholder->sha256, $hashes['sha256'])) {
			@unlink($temp);
			throw new VerificationFailedException('Downloaded copy of ' . $placeholder->objectKey . ' differs on local disk');
		}
		if (!@chmod($temp, $mode & 0777) || !@touch($temp, $mtime)) {
			@unlink($temp);
			throw new \RuntimeException('Cannot set permissions or mtime on ' . $temp);
		}
		return $temp;
	}

	private function recordCached(TieringWrapper $wrapper, string $path, Placeholder $placeholder, string $physical): void {
		$now = $this->time->getTime();
		try {
			$fileId = $wrapper->getCache()->getId($path);
			$object = $this->objects->touchReference($placeholder, $now);
			$after = FileSwap::lstat($physical);
			if ($fileId > 0 && $after !== null) {
				$this->index->put($fileId, $object->id, FileState::CACHED, $wrapper->getCache()->getNumericStorageId(),
					$after['size'], $after['mtime'], $after['ino'], $now, $now);
				$this->queue->remove($fileId);
				$this->events->add('recalled', $fileId, $object->id, ['size' => $placeholder->size], $now);
			}
		} catch (\Throwable $e) {
			// The file is complete and correct; only bookkeeping failed. It
			// will be treated as hot and tiered again later.
			$this->logger->warning('Recalled {path} but could not update the index', ['app' => 'nctier', 'path' => $path, 'exception' => $e]);
		}
	}

	private function assertFreeSpace(string $physical, int $size): void {
		$free = @disk_free_space(dirname($physical));
		if ($free !== false && $free - $size < $this->settings->minFreeBytes()) {
			throw new \RuntimeException(sprintf('Not enough free local space to bring back %d bytes', $size));
		}
	}

	private function fitsCacheBudget(int $size): bool {
		$stats = $this->index->statistics();
		$cached = $stats[FileState::name(FileState::CACHED)]['bytes'] ?? 0;
		return $cached + $size <= $this->settings->cacheBudgetBytes();
	}
}

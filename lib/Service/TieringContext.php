<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\EventLog;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Storage\TieringWrapper;
use OCA\NcTier\Store\StoreUnavailableException;
use OCA\NcTier\Stream\ContentMismatchException;
use OCA\NcTier\Stream\ObjectReadStream;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IHomeStorage;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\ITempManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Everything the storage wrapper needs, in one long-lived service. The
 * wrapper itself is created once per mount and must stay cheap.
 */
class TieringContext {
	/** Placeholder copies remembered for the index, at most. */
	private const MAX_NEW_COPIES = 10_000;

	private ICache $cache;

	/** @var list<array{storage: int, path: string, objectId: int, size: int, mtime: int}> */
	private array $newCopies = [];

	public function __construct(
		private readonly PlaceholderProvider $placeholders,
		private readonly StoreProvider $stores,
		private readonly ObjectRepository $objects,
		private readonly ITimeFactory $time,
		private readonly IConfig $config,
		private readonly ITempManager $tempManager,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('nctier');
	}

	public function placeholders(): PlaceholderFile {
		return $this->placeholders->files();
	}

	/**
	 * Open a cold file for reading. Contacts the store before returning, so an
	 * unreachable NAS turns into a clean "cannot open" (HTTP 503) instead of a
	 * broken transfer.
	 *
	 * @return resource|false
	 */
	public function openCold(TieringWrapper $storage, string $path, Placeholder $placeholder) {
		if ($this->stores->isMarkedDown()) {
			$this->logger->info('Cold file not available, store is offline: {path}', ['app' => 'nctier', 'path' => $path, 'reason' => $this->stores->downReason()]);
			return false;
		}
		try {
			$store = $this->stores->storeFor($placeholder);
			$stat = $store->stat($placeholder->objectKey);
		} catch (StoreUnavailableException $e) {
			$this->stores->markDown($e->getMessage());
			$this->logger->warning('Cold storage unreachable while opening {path}: {message}', ['app' => 'nctier', 'path' => $path, 'message' => $e->getMessage()]);
			return false;
		} catch (\Throwable $e) {
			$this->logger->error('Cannot open cold file {path}', ['app' => 'nctier', 'path' => $path, 'exception' => $e]);
			return false;
		}
		if ($stat === null || $stat->size !== $placeholder->size) {
			$this->logger->critical('Remote object {key} for {path} is {problem}', [
				'app' => 'nctier',
				'key' => $placeholder->objectKey,
				'path' => $path,
				'problem' => $stat === null ? 'missing' : 'the wrong size (' . $stat->size . ' instead of ' . $placeholder->size . ')',
			]);
			return false;
		}

		$this->afterColdOpen($storage, $path);

		$logger = $this->logger;
		$stores = $this->stores;
		$container = $this->container;
		$key = $placeholder->objectKey;
		return ObjectReadStream::open(
			$store->rangeReader($key),
			$placeholder->size,
			$placeholder->sha256,
			static function (string $message, ?\Throwable $previous) use ($logger, $stores, $container, $placeholder, $key, $path): void {
				if ($previous instanceof StoreUnavailableException) {
					$stores->markDown($previous->getMessage());
				}
				if ($previous instanceof ContentMismatchException) {
					$container->get(DamagedObjects::class)->report($placeholder, $path, $message);
					return;
				}
				$level = str_contains($message, 'SHA-256') ? 'critical' : 'error';
				$logger->log($level, 'Reading cold object {key} for {path} failed: {message}', [
					'app' => 'nctier', 'key' => $key, 'path' => $path, 'message' => $message, 'exception' => $previous,
				]);
			},
		);
	}

	public function recallNow(TieringWrapper $storage, string $path, Placeholder $placeholder): bool {
		try {
			return $this->container->get(RecallService::class)->recallInPlace($storage, $path, $placeholder, false);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not bring {path} back from cold storage: {message}', ['app' => 'nctier', 'path' => $path, 'message' => $e->getMessage(), 'exception' => $e]);
			return false;
		}
	}

	/**
	 * A verified temporary copy of a cold file, for getLocalFile() when it
	 * cannot be recalled in place.
	 */
	public function temporaryCopy(TieringWrapper $storage, string $path, Placeholder $placeholder): string|false {
		$source = $this->openCold($storage, $path, $placeholder);
		if (!is_resource($source)) {
			return false;
		}
		$temp = $this->tempManager->getTemporaryFile(pathinfo($path, PATHINFO_EXTENSION));
		if ($temp === false) {
			fclose($source);
			return false;
		}
		$target = fopen($temp, 'wb');
		$copied = $target === false ? false : stream_copy_to_stream($source, $target);
		fclose($source);
		if ($target !== false) {
			fclose($target);
		}
		if ($copied !== $placeholder->size) {
			@unlink($temp);
			return false;
		}
		return $temp;
	}

	/**
	 * Copy a placeholder as a placeholder (no transfer, no disk space): the
	 * copy references the same immutable remote object. With the storage and
	 * the path of the copy in it, the copy is remembered for the index.
	 */
	/**
	 * @param ?int $mtime the copy's modification time; by default now, as a
	 *        copy gets one (a move keeps the original's)
	 */
	public function copyOnWrite(string $sourcePhysical, string $targetPhysical, Placeholder $placeholder, ?TieringWrapper $storage = null, string $targetPath = '', ?int $mtime = null): bool {
		$now = $this->time->getTime();
		$mtime ??= $now;
		try {
			$object = $this->objects->touchReference($placeholder, $now);
		} catch (\Throwable $e) {
			$this->logger->error('Cannot record a new reference to {key}; refusing to copy', ['app' => 'nctier', 'key' => $placeholder->objectKey, 'exception' => $e]);
			return false;
		}
		$permissions = @fileperms($sourcePhysical);
		$permissions = $permissions === false ? 0644 : $permissions & 0777;
		try {
			$temp = $this->placeholders()->createTemp($targetPhysical, $placeholder, $mtime, $permissions);
		} catch (\Throwable $e) {
			$this->logger->error('Cannot create placeholder copy at {path}', ['app' => 'nctier', 'path' => $targetPhysical, 'exception' => $e]);
			return false;
		}
		if (!@rename($temp, $targetPhysical)) {
			@unlink($temp);
			return false;
		}
		if ($storage !== null) {
			$this->rememberCopy($storage, $targetPath, $object->id, $placeholder, $mtime);
		}
		try {
			$this->container->get(EventLog::class)->add('copy-on-write', null, $object->id, ['target' => basename($targetPhysical)], $now);
		} catch (\Throwable) {
			// The copy itself succeeded; the log entry is not essential.
		}
		return true;
	}

	/**
	 * The placeholder copies made since the last call. A copy of a cold file
	 * is cold, but it has no file id until Nextcloud has added it to its file
	 * cache, after the copy: FileStateService indexes it then (design §8.5).
	 *
	 * @return list<array{storage: int, path: string, objectId: int, size: int, mtime: int}>
	 */
	public function takeNewCopies(): array {
		$copies = $this->newCopies;
		$this->newCopies = [];
		return $copies;
	}

	/**
	 * Copies into versions and the trash bin do not show in the Files app;
	 * they are left out. $mtime is the copy's on disk, the time of the copy,
	 * which Nextcloud records for it too.
	 */
	private function rememberCopy(TieringWrapper $storage, string $path, int $objectId, Placeholder $placeholder, int $mtime): void {
		if (count($this->newCopies) >= self::MAX_NEW_COPIES) {
			return;
		}
		try {
			if ($storage->instanceOfStorage(IHomeStorage::class) && !str_starts_with($path, 'files/')) {
				return;
			}
			$this->newCopies[] = [
				'storage' => $storage->getCache()->getNumericStorageId(),
				'path' => $path,
				'objectId' => $objectId,
				'size' => $placeholder->size,
				'mtime' => $mtime,
			];
		} catch (\Throwable $e) {
			$this->logger->debug('Could not remember a copy for the index', ['app' => 'nctier', 'exception' => $e]);
		}
	}

	/**
	 * Copy a normal file exactly like Local::copy() does.
	 */
	public function rawCopy(string $sourcePhysical, string $targetPhysical): bool {
		$umask = $this->config->getSystemValue('localstorage.umask', 0022);
		$old = umask(is_int($umask) ? $umask : 0022);
		try {
			if ($this->config->getSystemValueBool('localstorage.unlink_on_truncate', false) && is_file($targetPhysical)) {
				@unlink($targetPhysical);
			}
			return copy($sourcePhysical, $targetPhysical);
		} finally {
			umask($old);
		}
	}

	public function reportDamaged(TieringWrapper $storage, string $path, \Throwable $e): void {
		$key = 'damaged:' . md5($storage->getId() . '::' . $path);
		if ($this->cache->get($key) !== null) {
			return;
		}
		$this->cache->set($key, 1, 3600);
		$this->logger->critical('Damaged placeholder at {path} on {storage}: {message}. The file is not served and garbage collection is suspended until this is resolved.', [
			'app' => 'nctier',
			'path' => $path,
			'storage' => $storage->getId(),
			'message' => $e->getMessage(),
		]);
	}

	/**
	 * A read for a preview (design §8.5) leaves the file cold.
	 */
	public function isPreviewRequest(): bool {
		try {
			return $this->container->get(RequestKind::class)->isPreview();
		} catch (\Throwable) {
			return false;
		}
	}

	private function afterColdOpen(TieringWrapper $storage, string $path): void {
		if (\OC::$CLI || $this->isPreviewRequest()) {
			return;
		}
		try {
			if (!$this->container->get(Settings::class)->recallOnAccess()) {
				return;
			}
			$fileId = $storage->getCache()->getId($path);
			if ($fileId > 0) {
				$this->container->get(RecallQueue::class)->request($fileId, $this->time->getTime());
			}
		} catch (\Throwable $e) {
			$this->logger->debug('Could not queue recall', ['app' => 'nctier', 'exception' => $e]);
		}
	}
}

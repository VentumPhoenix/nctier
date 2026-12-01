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
use OCA\NcTier\Notification\UserNotices;
use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Storage\TieringWrapper;
use OCA\NcTier\Store\StoreUnavailableException;
use OCA\NcTier\Stream\ContentMismatchException;
use OCA\NcTier\Stream\ObjectReadStream;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IHomeStorage;
use OCP\Files\Storage\IStorage;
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

	/** @var array<string, true> objects the store has just answered for (problemOpening) */
	private array $answered = [];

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
		$key = $placeholder->objectKey;
		if (isset($this->answered[$key])) {
			unset($this->answered[$key]);
		} elseif (($problem = $this->check($storage, $path, $placeholder)) !== null) {
			$this->tellUserAbout($problem, $storage, $path);
			return false;
		}
		try {
			$store = $this->stores->storeFor($placeholder);
		} catch (\Throwable $e) {
			$this->logger->error('Cold file {path} on {storage} not opened: {message}', ['app' => 'nctier', 'path' => $path, 'storage' => $storage->getId(), 'message' => $e->getMessage(), 'exception' => $e]);
			$this->tellUserAbout(ColdFileProblem::FAILED, $storage, $path);
			return false;
		}

		$this->afterColdOpen($storage, $path);

		$logger = $this->logger;
		$stores = $this->stores;
		$container = $this->container;
		$tell = fn (string $problem): string => $this->tellUserAbout($problem, $storage, $path);
		return ObjectReadStream::open(
			$store->rangeReader($key),
			$placeholder->size,
			$placeholder->sha256,
			static function (string $message, ?\Throwable $previous) use ($logger, $stores, $container, $tell, $placeholder, $key, $path): void {
				if ($previous instanceof ContentMismatchException) {
					$container->get(DamagedObjects::class)->report($placeholder, $path, $message);
					$tell(ColdFileProblem::DAMAGED);
					return;
				}
				$offline = $previous instanceof StoreUnavailableException;
				if ($offline) {
					// Logged once for the whole outage.
					$stores->markDown($previous->getMessage());
					$tell(ColdFileProblem::OFFLINE);
				}
				$logger->log($offline ? 'info' : 'error', 'Reading cold object {key} for {path} failed: {message}', [
					'app' => 'nctier', 'key' => $key, 'path' => $path, 'message' => $message, 'exception' => $previous,
				]);
			},
		);
	}

	/**
	 * Before a web request reads a file (Dav\ColdFilePlugin): if it is a cold
	 * file that cannot be read now, why not, as a ColdFileProblem. Logged and
	 * told to the user like a failed open. Null for every other file, and for
	 * a cold file whose store answered: opening it then does not ask the
	 * store again.
	 *
	 * @param string $name the file's name as the user sees it
	 */
	public function problemOpening(IStorage $storage, string $internalPath, string $name, int $fileId): ?string {
		$located = TieringWrapper::below($storage, $internalPath);
		if ($located === null) {
			return null;
		}
		[$wrapper, $path] = $located;
		try {
			$placeholder = $wrapper->probe($path);
		} catch (InvalidPlaceholderException $e) {
			$this->reportDamaged($wrapper, $path, $e);
			return $this->tellUser(ColdFileProblem::FAILED, $name, $fileId);
		}
		if ($placeholder === null) {
			return null;
		}
		$problem = $this->check($wrapper, $path, $placeholder);
		if ($problem !== null) {
			return $this->tellUser($problem, $name, $fileId);
		}
		$this->answered[$placeholder->objectKey] = true;
		return null;
	}

	/**
	 * Can the store serve this cold file now? Asks it for the size of the
	 * object, unless the breaker is open; logs what it finds. An object the
	 * store does not have, or not in full, is reported like one that turned
	 * out damaged while reading: administrators are told.
	 *
	 * @return ?string a ColdFileProblem, or null if it can
	 */
	private function check(TieringWrapper $storage, string $path, Placeholder $placeholder): ?string {
		$context = ['app' => 'nctier', 'path' => $path, 'storage' => $storage->getId()];
		if ($this->stores->isMarkedDown()) {
			$this->logger->info('Cold file {path} on {storage} not opened: the cold storage cannot be reached', $context);
			return ColdFileProblem::OFFLINE;
		}
		try {
			$stat = $this->stores->storeFor($placeholder)->stat($placeholder->objectKey);
		} catch (StoreUnavailableException $e) {
			// Logged once for the whole outage.
			$this->stores->markDown($e->getMessage());
			$this->logger->info('Cold file {path} on {storage} not opened: the cold storage cannot be reached', $context);
			return ColdFileProblem::OFFLINE;
		} catch (\Throwable $e) {
			$this->logger->error('Cold file {path} on {storage} not opened: {message}', $context + ['message' => $e->getMessage(), 'exception' => $e]);
			return ColdFileProblem::FAILED;
		}
		if ($stat === null || $stat->size !== $placeholder->size) {
			$this->container->get(DamagedObjects::class)->report($placeholder, $path, $stat === null
				? 'missing'
				: sprintf('%d bytes instead of %d', $stat->size, $placeholder->size));
			return ColdFileProblem::DAMAGED;
		}
		if ($this->stores->offlineSince() !== null) {
			// It answered: the outage is over.
			$this->stores->markUp();
		}
		return null;
	}

	/**
	 * @return string $problem
	 */
	private function tellUserAbout(string $problem, TieringWrapper $storage, string $path): string {
		$fileId = 0;
		try {
			$fileId = max(0, (int)$storage->getCache()->getId($path));
		} catch (\Throwable) {
			// Only for the link in the notification.
		}
		return $this->tellUser($problem, basename($path), $fileId);
	}

	/**
	 * Tell the user of this request, if any, why a cold file did not open. A
	 * preview that cannot be made is no file the user tried to open.
	 *
	 * @return string $problem
	 */
	private function tellUser(string $problem, string $name, int $fileId): string {
		if ($this->isPreviewRequest()) {
			return $problem;
		}
		try {
			$this->container->get(UserNotices::class)->couldNotOpen($problem, $name, $fileId);
		} catch (\Throwable $e) {
			$this->logger->debug('Could not tell the user why a cold file did not open', ['app' => 'nctier', 'exception' => $e]);
		}
		return $problem;
	}

	public function recallNow(TieringWrapper $storage, string $path, Placeholder $placeholder): bool {
		try {
			return $this->container->get(RecallService::class)->recallInPlace($storage, $path, $placeholder, false);
		} catch (StoreUnavailableException $e) {
			// The outage itself is logged once, when it starts.
			$this->logger->info('Could not bring {path} back from cold storage: {message}', ['app' => 'nctier', 'path' => $path, 'message' => $e->getMessage()]);
			$this->tellUserAbout(ColdFileProblem::OFFLINE, $storage, $path);
			return false;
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

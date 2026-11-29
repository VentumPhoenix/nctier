<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Service\FaultInjector;
use OCA\NcTier\Service\Outcome;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\StoreProvider;
use OCA\NcTier\Service\TieringRunner;
use OCA\NcTier\Store\ObjectStat;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\StoreCapabilities;
use OCA\NcTier\Store\UploadResult;
use OCA\NcTier\Store\UploadSource;
use OCA\NcTier\Store\VerificationFailedException;
use OCA\NcTier\Stream\RangeReader;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Uploading a file to the NAS (design §7.1): which files qualify, and that
 * a failed or overtaken upload leaves nothing behind.
 */
final class UploadTest extends IntegrationTestCase {
	public function testFileWithHardLinksIsLeftAlone(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		$physical = $this->physicalPath($file);
		$link = dirname($physical, 2) . '/hardlink-' . bin2hex(random_bytes(4));
		self::assertTrue(link($physical, $link));
		try {
			$this->tier();
			$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
			self::assertNull(Server::get(FileIndex::class)->get($file->getId()));
		} finally {
			unlink($link);
		}
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	public function testSymlinkInTheDataDirectoryIsNeverReplaced(): void {
		$uid = $this->createUser();
		$content = self::randomContent(200_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$physical = $this->physicalPath($file);
		$target = dirname($physical, 2) . '/elsewhere-' . bin2hex(random_bytes(4));
		rename($physical, $target);
		symlink($target, $physical);

		$this->tier();

		self::assertTrue(is_link($physical), 'The symlink must stay a symlink');
		self::assertSame($target, readlink($physical));
		self::assertSame($content, file_get_contents($target));
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()));
	}

	/**
	 * Something wrote to the file without telling Nextcloud: its file cache
	 * entry no longer matches the disk. Uploading what the disk holds would
	 * replace content Nextcloud does not know about.
	 */
	public function testFileChangedBehindNextcloudsBackWaitsForAScan(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		file_put_contents($this->physicalPath($file), 'appended outside Nextcloud', FILE_APPEND);

		$this->tier();
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()));

		$this->occ('files:scan', $uid);
		$this->age($this->file($uid, 'a.jpg'));
		$content = (string)file_get_contents($this->physicalPath($file));
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	/**
	 * After a database restore, cold files have no index rows. The next run
	 * finds their placeholders and indexes them again; nothing is uploaded a
	 * second time (design §7.1 step 2).
	 */
	public function testColdFileWithoutAnIndexRowIsIndexedAgainNotUploaded(): void {
		$uid = $this->createUser();
		$placeholder = $this->coldFile($uid, 'a.jpg', $content = self::randomContent(200_000));
		$fileId = $this->file($uid, 'a.jpg')->getId();
		Server::get(\OCP\IDBConnection::class)->getQueryBuilder()->delete('nctier_files')->executeStatement();
		$onTheNas = $this->objectsOnTheNas();

		$this->uploadOnly();

		$row = Server::get(FileIndex::class)->get($fileId);
		self::assertSame(FileState::COLD, $row?->state);
		$object = Server::get(\OCA\NcTier\Db\ObjectRepository::class)->find((int)$row?->objectId);
		self::assertSame($placeholder->objectKey, $object?->objectKey);
		self::assertSame($onTheNas, $this->objectsOnTheNas(), 'Nothing is uploaded a second time');
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	/**
	 * An upload interrupted by a crash leaves an object that nothing refers
	 * to; garbage collection removes it after a day (design §7.2).
	 */
	public function testAbandonedUploadIsRemovedAfterADay(): void {
		$this->settings->set('gc_retention_days', '0');
		$objects = Server::get(\OCA\NcTier\Db\ObjectRepository::class);
		$storeId = (string)$this->settings->storeId();
		$keys = [];
		foreach (['old' => time() - 25 * 3600, 'recent' => time() - 3600] as $age => $createdAt) {
			$keys[$age] = \OCA\NcTier\Store\ObjectPaths::newKey();
			$objects->createUploading($storeId, $keys[$age], 1000, null, $createdAt);
			$path = $this->objectPathOfKey($keys[$age]);
			@mkdir(dirname($path), 0770, true);
			file_put_contents($path, str_repeat('x', 1000));
		}

		[, $gc] = $this->sweepAndCollect();

		self::assertSame(1, $gc->staleUploadsRemoved);
		self::assertFileDoesNotExist($this->objectPathOfKey($keys['old']));
		self::assertFileExists($this->objectPathOfKey($keys['recent']), 'It may still be running');
	}

	/**
	 * A home connection must stay usable while tiering runs (design §8.4).
	 */
	public function testBandwidthLimitsAreHonoured(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', $content = self::randomContent(600 * 1024));
		$this->age($file);
		$this->settings->set('upload_kibps', '200');
		$this->settings->set('download_kibps', '200');
		try {
			$started = microtime(true);
			$this->uploadOnly();
			self::assertGreaterThan(2.0, microtime(true) - $started, '600 KiB at 200 KiB/s take about three seconds');
			$this->evictOnly();
			$started = microtime(true);
			self::assertTrue(Server::get(\OCA\NcTier\Service\RecallService::class)->recallFile($file->getId(), false)->isDone());
			self::assertGreaterThan(2.0, microtime(true) - $started);
			self::assertSame($content, file_get_contents($this->physicalPath($file)));
		} finally {
			$this->settings->set('upload_kibps', '0');
			$this->settings->set('download_kibps', '0');
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function changeMoments(): array {
		return [
			'while it is transferred' => ['upload.before'],
			'right after the transfer' => ['upload.after'],
		];
	}

	#[DataProvider('changeMoments')]
	public function testFileChangedWhileItIsUploadedStaysLocalAndLeavesNothingOnTheNas(string $moment): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		$physical = $this->physicalPath($file);

		FaultInjector::onNext($moment, static function () use ($physical): void {
			// A writer outside Nextcloud's locks, e.g. a sync tool on the server.
			file_put_contents($physical, 'more', FILE_APPEND);
		});
		$report = Server::get(TieringRunner::class)->runUploads(new RunOptions(false, true));

		self::assertSame(0, $report->counts[Outcome::DONE] ?? 0);
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()), 'The file must stay hot');
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertStringEndsWith('more', (string)file_get_contents($physical));
		self::assertSame([], $this->objectsOnTheNas(), 'The abandoned upload must be removed');
	}

	public function testUploadThatFailsVerificationIsRemovedAndTheRunGoesOn(): void {
		$uid = $this->createUser();
		// The largest file goes first.
		$first = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$second = $this->writeFile($uid, 'b.jpg', self::randomContent(200_000));
		$this->age($first);
		$this->age($second);
		$this->failNextUploadVerification();

		$report = Server::get(TieringRunner::class)->runUploads(new RunOptions(false, true));

		self::assertCount(1, $report->errors, implode("\n", $report->errors));
		self::assertSame(1, $report->counts[Outcome::DONE] ?? 0, 'The run must go on with the next file');
		self::assertNull(Server::get(FileIndex::class)->get($first->getId()));
		self::assertSame(FileState::CACHED, Server::get(FileIndex::class)->get($second->getId())?->state);
		self::assertCount(1, $this->objectsOnTheNas(), 'Only the verified upload may stay on the NAS');
	}

	/**
	 * Only `files/` in a home folder is a tiering source (design §8.2): never
	 * the trash bin or old versions, even when they qualify otherwise.
	 */
	public function testTrashBinAndVersionsAreNeverTiered(): void {
		$uid = $this->createUser();
		$this->loginAsUser($uid);
		$this->writeFile($uid, 'trashed.jpg', self::randomContent(200_000));
		$this->file($uid, 'trashed.jpg')->delete();
		$this->writeFile($uid, 'v.jpg', self::randomContent(200_000));
		$this->file($uid, 'v.jpg')->putContent(self::randomContent(210_000));
		$root = Server::get(IRootFolder::class);
		$others = [];
		foreach (['files_trashbin/files', 'files_versions'] as $folder) {
			foreach ($root->get('/' . $uid . '/' . $folder)->getDirectoryListing() as $node) {
				self::assertInstanceOf(File::class, $node);
				$this->age($node);
				$others[] = $node;
			}
		}
		self::assertCount(2, $others);

		$this->tier();

		foreach ($others as $node) {
			$this->assertNotPlaceholder($node);
			self::assertNull(Server::get(FileIndex::class)->get($node->getId()), $node->getPath());
		}
	}

	/**
	 * @return list<string> object files in the test store
	 */
	private function objectsOnTheNas(): array {
		$found = [];
		if (!is_dir($this->storeDir . '/objects')) {
			return [];
		}
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->storeDir . '/objects', \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $entry) {
			/** @var \SplFileInfo $entry */
			if ($entry->isFile() && !str_ends_with($entry->getFilename(), '.meta.json')) {
				$found[] = $entry->getFilename();
			}
		}
		return $found;
	}

	/**
	 * The store reports a failed verification for the next upload, after the
	 * object was written, as when the NAS stored different bytes.
	 */
	private function failNextUploadVerification(): void {
		$provider = Server::get(StoreProvider::class);
		$inner = $provider->store();
		$property = new \ReflectionProperty(StoreProvider::class, 'store');
		$property->setValue($provider, new FailsVerificationOnce($inner));
	}
}

/**
 * A store that passes everything on, except that the first upload fails
 * verification after the object was written.
 */
final class FailsVerificationOnce implements RemoteStore {
	private bool $failed = false;

	public function __construct(
		private readonly RemoteStore $inner,
	) {
	}

	public function upload(string $key, UploadSource $source): UploadResult {
		$result = $this->inner->upload($key, $source);
		if (!$this->failed) {
			$this->failed = true;
			throw new VerificationFailedException('the NAS stored different bytes (test)');
		}
		return $result;
	}

	public function type(): string {
		return $this->inner->type();
	}

	public function describe(): string {
		return $this->inner->describe();
	}

	public function ping(): void {
		$this->inner->ping();
	}

	public function capabilities(): StoreCapabilities {
		return $this->inner->capabilities();
	}

	public function readFile(string $relativePath): ?string {
		return $this->inner->readFile($relativePath);
	}

	public function writeFile(string $relativePath, string $data): void {
		$this->inner->writeFile($relativePath, $data);
	}

	public function listRoot(): array {
		return $this->inner->listRoot();
	}

	public function initializeLayout(): void {
		$this->inner->initializeLayout();
	}

	public function stat(string $key): ?ObjectStat {
		return $this->inner->stat($key);
	}

	public function verify(string $key, int $size, string $sha256, string $md5, bool $deep): void {
		$this->inner->verify($key, $size, $sha256, $md5, $deep);
	}

	public function rangeReader(string $key): RangeReader {
		return $this->inner->rangeReader($key);
	}

	public function moveToTrash(string $key, string $day): void {
		$this->inner->moveToTrash($key, $day);
	}

	public function restoreFromTrash(string $key, string $day): void {
		$this->inner->restoreFromTrash($key, $day);
	}

	public function purgeTrashed(string $key, string $day): void {
		$this->inner->purgeTrashed($key, $day);
	}

	public function deleteUnreferenced(string $key): void {
		$this->inner->deleteUnreferenced($key);
	}

	public function iterateObjects(): \Generator {
		yield from $this->inner->iterateObjects();
	}

	public function cleanupTemporary(int $olderThanSeconds): int {
		return $this->inner->cleanupTemporary($olderThanSeconds);
	}
}

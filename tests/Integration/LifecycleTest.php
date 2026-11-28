<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\TieringRunner;
use OCP\Server;

/**
 * Tier → read → recall → evict, and everything Nextcloud and its clients see
 * must stay the same throughout (design §2, P6).
 */
final class LifecycleTest extends IntegrationTestCase {
	public function testWrapperIsActiveOnHomeStorage(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', 'x');
		$this->wrapper($file);
		self::assertTrue($this->wrapper($file)->isDirectlyLocal());
	}

	public function testTieredFileReadsBackIdenticallyAndMetadataIsUnchanged(): void {
		$uid = $this->createUser();
		$content = self::randomContent(3 * 1024 * 1024 + 17);
		$file = $this->writeFile($uid, 'Photos/holiday.jpg', $content);
		$this->age($file);
		$before = $this->cacheEntry($file);

		$this->tier();

		$file = $this->file($uid, 'Photos/holiday.jpg');
		$placeholder = $this->assertPlaceholder($file);
		self::assertSame(hash('sha256', $content), $placeholder->sha256);
		self::assertSame($before, $this->cacheEntry($file), 'File cache entry must not change');
		clearstatcache();
		self::assertSame(strlen($content), filesize($this->physicalPath($file)));
		self::assertSame($before['mtime'], filemtime($this->physicalPath($file)));
		self::assertLessThan(256 * 1024, PlaceholderFile::allocatedBytes($this->physicalPath($file)), 'Placeholder must be sparse');

		self::assertSame($content, $file->getContent());
		$handle = $file->fopen('r');
		self::assertSame($content, stream_get_contents($handle));
		fclose($handle);
		self::assertSame(FileState::COLD, Server::get(FileIndex::class)->get($file->getId())?->state);
	}

	public function testRangeReadsOnColdFile(): void {
		$uid = $this->createUser();
		$content = self::randomContent(2 * 1024 * 1024);
		$file = $this->writeFile($uid, 'video.mp4', $content);
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'video.mp4'));

		$handle = $this->file($uid, 'video.mp4')->fopen('r');
		self::assertSame(0, fseek($handle, 1_500_000));
		self::assertSame(substr($content, 1_500_000, 4096), fread($handle, 4096));
		self::assertSame(0, fseek($handle, 100));
		self::assertSame(substr($content, 100, 50), fread($handle, 50));
		fclose($handle);
	}

	public function testSmallAndRecentAndOtherTypesStayLocal(): void {
		$uid = $this->createUser();
		$small = $this->writeFile($uid, 'small.jpg', self::randomContent(10_000));
		$this->age($small);
		$recent = $this->writeFile($uid, 'recent.jpg', self::randomContent(200_000));
		$document = $this->writeFile($uid, 'notes.txt', self::randomContent(200_000));
		$this->age($document);

		$this->tier();

		$this->assertNotPlaceholder($this->file($uid, 'small.jpg'));
		$this->assertNotPlaceholder($this->file($uid, 'recent.jpg'));
		$this->assertNotPlaceholder($this->file($uid, 'notes.txt'));
		self::assertSame($recent->getId(), $this->file($uid, 'recent.jpg')->getId());
	}

	public function testDryRunChangesNothing(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$this->age($file);
		$report = Server::get(TieringRunner::class)->runUploads(new RunOptions(true, true));
		self::assertSame(1, $report->candidates);
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()));
	}

	public function testRecallAndEvictAgainWithoutNewUpload(): void {
		$uid = $this->createUser();
		$content = self::randomContent(500_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$objectBefore = Server::get(FileIndex::class)->get($file->getId())?->objectId;
		$entryBefore = $this->cacheEntry($this->file($uid, 'a.jpg'));

		$outcome = Server::get(RecallService::class)->recallFile($file->getId(), false);
		self::assertTrue($outcome->isDone(), (string)$outcome);
		$file = $this->file($uid, 'a.jpg');
		$this->assertNotPlaceholder($file);
		self::assertSame($content, file_get_contents($this->physicalPath($file)));
		self::assertSame($entryBefore, $this->cacheEntry($file));
		$row = Server::get(FileIndex::class)->get($file->getId());
		self::assertSame(FileState::CACHED, $row?->state);

		// The cache TTL has passed: evicting reuses the existing remote copy.
		$this->settings->set('cache_ttl_days', '1');
		$this->backdateCachedAt($file->getId(), 3);
		$this->tier();
		$file = $this->file($uid, 'a.jpg');
		$this->assertPlaceholder($file);
		self::assertSame($objectBefore, Server::get(FileIndex::class)->get($file->getId())?->objectId);
		self::assertSame($content, $file->getContent());
	}

	public function testAppendToColdFileRecallsFirst(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));

		$storage = $file->getStorage();
		$handle = $storage->fopen($file->getInternalPath(), 'a');
		self::assertIsResource($handle);
		fwrite($handle, 'APPENDED');
		fclose($handle);

		$file = $this->file($uid, 'a.jpg');
		$this->assertNotPlaceholder($file);
		self::assertSame($content . 'APPENDED', file_get_contents($this->physicalPath($file)));
	}

	public function testOverwriteReplacesPlaceholder(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));

		$file->putContent('new content');
		$file = $this->file($uid, 'a.jpg');
		$this->assertNotPlaceholder($file);
		self::assertSame('new content', $file->getContent());
	}

	public function testHashOfColdFileUsesStoredChecksum(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$storage = $this->file($uid, 'a.jpg')->getStorage();
		self::assertSame(hash('sha256', $content), $storage->hash('sha256', $file->getInternalPath()));
		self::assertSame(md5($content), $storage->hash('md5', $file->getInternalPath()));
		self::assertSame(hash('sha1', $content), $storage->hash('sha1', $file->getInternalPath()));
	}

	public function testGetLocalFileReturnsRealContent(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));

		$path = $this->file($uid, 'a.jpg')->getStorage()->getLocalFile($file->getInternalPath());
		self::assertIsString($path);
		self::assertSame($content, file_get_contents($path));
	}

	private function backdateCachedAt(int $fileId, int $days): void {
		$db = Server::get(\OCP\IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('nctier_files')
			->set('cached_at', $qb->createNamedParameter(time() - $days * 86400, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}

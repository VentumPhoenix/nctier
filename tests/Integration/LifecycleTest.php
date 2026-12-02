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

	/**
	 * Moving a file to the NAS, reading it and bringing it back stream it in
	 * pieces: memory does not grow with the size of the file (design §5.5).
	 */
	public function testTransfersDoNotHoldTheFileInMemory(): void {
		if (!function_exists('memory_reset_peak_usage')) {
			self::markTestSkipped('Needs PHP 8.2 to measure');
		}
		$uid = $this->createUser();
		$megabytes = 96;
		$file = $this->userFolder($uid)->newFile('big.mp4');
		$out = $file->fopen('w');
		$expected = hash_init('sha256');
		for ($i = 0; $i < $megabytes; $i++) {
			$chunk = random_bytes(1024 * 1024);
			fwrite($out, $chunk);
			hash_update($expected, $chunk);
		}
		fclose($out);
		unset($chunk);
		$sha256 = hash_final($expected);
		$this->age($this->file($uid, 'big.mp4'));
		$limit = 24 * 1024 * 1024;

		$grew = $this->memoryOf(fn () => $this->tier());
		$this->assertPlaceholder($this->file($uid, 'big.mp4'));
		self::assertLessThan($limit, $grew, 'Moving ' . $megabytes . ' MiB to the NAS');

		$read = null;
		$grew = $this->memoryOf(function () use ($uid, &$read): void {
			$in = $this->file($uid, 'big.mp4')->fopen('r');
			$hash = hash_init('sha256');
			while (!feof($in)) {
				$data = fread($in, 1024 * 1024);
				if ($data === false || $data === '') {
					break;
				}
				hash_update($hash, $data);
			}
			fclose($in);
			$read = hash_final($hash);
		});
		self::assertSame($sha256, $read);
		self::assertLessThan($limit, $grew, 'Reading it from the NAS');

		$fileId = $this->file($uid, 'big.mp4')->getId();
		$grew = $this->memoryOf(fn () => self::assertTrue(Server::get(RecallService::class)->recallFile($fileId, false)->isDone()));
		$this->assertNotPlaceholder($this->file($uid, 'big.mp4'));
		self::assertLessThan($limit, $grew, 'Bringing it back');
		self::assertSame($sha256, hash_file('sha256', $this->physicalPath($this->file($uid, 'big.mp4'))));
	}

	/**
	 * How far memory rose above where it was while $work ran, in bytes.
	 */
	private function memoryOf(callable $work): int {
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$work();
		return memory_get_peak_usage() - $before;
	}

	public function testUnusualFileNamesGoThroughTheWholeLifecycle(): void {
		$this->settings->set('gc_retention_days', '0');
		$uid = $this->createUser();
		$names = [
			'Ünïcødé ✓ – Foto 東京.jpg',
			'with  two  spaces .jpg',
			"quote's & (brackets) [1] #hash %20.jpg",
			str_repeat('long-name-', 23) . '.jpg',
		];
		$contents = [];
		foreach ($names as $name) {
			$contents[$name] = self::randomContent(100_000);
			$this->age($this->writeFile($uid, 'Odd/' . $name, $contents[$name]));
		}
		$this->tier();
		$this->userFolder($uid)->get('Odd')->copy($this->userFolder($uid)->getPath() . '/Copies');
		foreach ($names as $name) {
			$this->assertPlaceholder($this->file($uid, 'Odd/' . $name));
			self::assertSame($contents[$name], $this->file($uid, 'Odd/' . $name)->getContent(), $name);
			self::assertSame($contents[$name], $this->file($uid, 'Copies/' . $name)->getContent(), $name);
			self::assertTrue(Server::get(RecallService::class)->recallFile($this->file($uid, 'Odd/' . $name)->getId(), false)->isDone(), $name);
			self::assertSame($contents[$name], file_get_contents($this->physicalPath($this->file($uid, 'Odd/' . $name))), $name);
		}
		[$sweep] = $this->sweepAndCollect();
		self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
	}

	public function testPlaceholderKeepsThePermissionsOfTheOriginal(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		chmod($this->physicalPath($file), 0640);
		clearstatcache();

		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		clearstatcache();
		self::assertSame(0640, fileperms($this->physicalPath($file)) & 0777);

		Server::get(RecallService::class)->recallFile($file->getId(), false);
		clearstatcache();
		self::assertSame(0640, fileperms($this->physicalPath($file)) & 0777);
	}

	/**
	 * Over the cache budget, the files used longest ago go first (design
	 * §7.2), not the ones that happen to have the lowest file id.
	 */
	public function testOverTheCacheBudgetTheLeastRecentlyUsedLeaveFirst(): void {
		$uid = $this->createUser();
		$access = Server::get(\OCA\NcTier\Db\AccessRepository::class);
		$lastUse = ['a.jpg' => 3, 'b.jpg' => 1, 'c.jpg' => 2];
		foreach (array_keys($lastUse) as $name) {
			$this->coldFile($uid, $name, self::randomContent(600_000));
			self::assertTrue(Server::get(RecallService::class)->recallFile($this->file($uid, $name)->getId(), false)->isDone());
		}
		foreach ($lastUse as $name => $daysAgo) {
			$fileId = $this->file($uid, $name)->getId();
			$this->backdateCachedAt($fileId, 5);
			$access->record($fileId, time() - $daysAgo * 86400);
		}
		// 1.8 MB cached, 1 MiB allowed: two have to go.
		$this->settings->set('cache_budget_mib', '1');

		$this->evictOnly();

		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$this->assertPlaceholder($this->file($uid, 'c.jpg'));
		$this->assertNotPlaceholder($this->file($uid, 'b.jpg'));
	}

	public function testTemporaryCopyOfGetLocalFileIsCleanedUp(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg');
		$this->settings->set('min_free_mib', (string)(1024 ** 3));
		$file = $this->file($uid, 'a.jpg');

		$temp = $file->getStorage()->getLocalFile($file->getInternalPath());
		self::assertIsString($temp);
		self::assertFileExists($temp);
		Server::get(\OCP\ITempManager::class)->clean();

		self::assertFileDoesNotExist($temp, 'Nextcloud removes temporary files at the end of the request');
	}

	/**
	 * Files flagged as encrypted (server-side encryption left-overs, end-to-end
	 * encrypted folders) are never tiered.
	 */
	public function testFilesMarkedEncryptedAreNeverTiered(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		$qb = Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->update('filecache')->set('encrypted', $qb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($file->getId(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->executeStatement();

		$this->tier();

		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
	}

	/**
	 * Some copy paths write every byte of a placeholder, holes included
	 * (design §6.3). Such a dense copy is still a placeholder.
	 */
	public function testDenseCopyOfAPlaceholderIsServedAndKeepsItsObject(): void {
		$this->settings->set('gc_retention_days', '0');
		$uid = $this->createUser();
		$original = $this->coldFile($uid, 'a.jpg', $content = self::randomContent(300_000));
		$bytes = (string)file_get_contents($this->physicalPath($this->file($uid, 'a.jpg')));
		$this->deletePermanently($uid, 'a.jpg');
		$folder = $this->userFolder($uid);
		$dense = $folder->getStorage()->getLocalFile($folder->getInternalPath()) . '/dense.jpg';
		file_put_contents($dense, $bytes);
		$this->occ('files:scan', $uid);
		self::assertGreaterThan(200_000, (int)PlaceholderFile::allocatedBytes($dense), 'Really dense');

		self::assertSame($content, $this->file($uid, 'dense.jpg')->getContent());
		for ($i = 0; $i < 2; $i++) {
			[, $gc] = $this->sweepAndCollect();
			self::assertSame(0, $gc->trashed);
		}
		self::assertFileExists($this->objectPath($original));
	}

	/**
	 * Reading a hot file costs nothing extra: no query of nctier's tables
	 * (design §6.4).
	 */
	public function testReadingAHotFileAsksNctierNothing(): void {
		$uid = $this->createUser();
		$this->writeFile($uid, 'a.jpg', $content = self::randomContent(200_000));
		$logger = Server::get(\OCP\Diagnostics\IQueryLogger::class);
		$logger->activate();

		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
		$handle = $this->file($uid, 'a.jpg')->fopen('r');
		stream_get_contents($handle);
		fclose($handle);

		$ours = array_filter($logger->getQueries(), static fn ($query): bool => str_contains((string)$query->getSql(), 'nctier_'));
		self::assertSame([], array_values(array_map(static fn ($query): string => (string)$query->getSql(), $ours)));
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

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCA\NcTier\Service\Outcome;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Store\StoreConfig;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Whatever goes wrong, no file may lose data and no read may return wrong
 * bytes (design §2, P1 and P5; §14).
 */
final class FailureModesTest extends IntegrationTestCase {
	public function testOfflineStoreFailsCleanlyAndKeepsEverything(): void {
		$uid = $this->createUser();
		$content = self::randomContent(400_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$entry = $this->cacheEntry($this->file($uid, 'a.jpg'));
		$config = $this->stores->config();

		// The NAS disappears.
		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();

		self::assertNotSame($content, $this->tryRead($uid, 'a.jpg'));
		$handle = $this->file($uid, 'a.jpg')->getStorage()->fopen($file->getInternalPath(), 'r');
		self::assertFalse($handle, 'Opening a cold file without the NAS must fail, not return placeholder bytes');
		self::assertSame($entry, $this->cacheEntry($this->file($uid, 'a.jpg')), 'The file must stay in the file cache');

		// Uploads keep working while the NAS is offline.
		$this->writeFile($uid, 'new.jpg', 'uploaded while offline');
		self::assertSame('uploaded while offline', $this->file($uid, 'new.jpg')->getContent());

		// The NAS comes back.
		$this->stores->saveConfig($config);
		$this->stores->markUp();
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	public function testCorruptObjectIsNeverServedInFull(): void {
		$uid = $this->createUser();
		$content = self::randomContent(700_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$placeholder = $this->assertPlaceholder($this->file($uid, 'a.jpg'));

		$object = $this->objectPath($placeholder);
		$handle = fopen($object, 'r+b');
		fseek($handle, 123_456);
		fwrite($handle, 'CORRUPTED');
		fclose($handle);

		self::assertNotSame($content, $this->tryRead($uid, 'a.jpg'));
		$stream = $this->file($uid, 'a.jpg')->fopen('r');
		$received = '';
		while (!feof($stream)) {
			$chunk = @fread($stream, 8192);
			if ($chunk === false || $chunk === '') {
				break;
			}
			$received .= $chunk;
		}
		fclose($stream);
		self::assertLessThan(strlen($content), strlen($received), 'A corrupt object must never be delivered completely');

		// Recall refuses corrupt data and leaves the placeholder alone.
		$outcome = Server::get(RecallService::class)->recallFile($file->getId(), false);
		self::assertFalse($outcome->isDone());
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$this->assertNoTempFiles(dirname($this->physicalPath($file)));
	}

	public function testDamagedPlaceholderIsNeverServedAsContent(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$physical = $this->physicalPath($file);
		$handle = fopen($physical, 'r+b');
		fseek($handle, 300);
		fwrite($handle, 'X');
		fclose($handle);

		$read = $this->tryRead($uid, 'a.jpg');
		self::assertTrue($read === null || !str_starts_with($read, PlaceholderFormat::MAGIC), 'Raw placeholder bytes must never be served');
		self::assertFalse($this->file($uid, 'a.jpg')->getStorage()->fopen($file->getInternalPath(), 'r'));
	}

	public function testFileChangedAfterUploadStaysLocal(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$this->age($file);
		$this->uploadOnly();
		self::assertSame(FileState::CACHED, Server::get(FileIndex::class)->get($file->getId())?->state);

		$changed = self::randomContent(300_000);
		$this->file($uid, 'a.jpg')->putContent($changed);
		$this->age($this->file($uid, 'a.jpg'));
		$this->evictOnly();

		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($changed, $this->file($uid, 'a.jpg')->getContent());
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()), 'The file must be hot again');
	}

	public function testCrashBeforeSwapLeavesOriginal(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->uploadOnly();

		foreach (['evict.temp_created', 'evict.before_rename'] as $point) {
			$this->injectFault($point);
			$this->evictOnly();
			$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
			self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
			$this->assertNoTempFiles(dirname($this->physicalPath($file)));
		}

		$this->injectFault('');
		$this->evictOnly();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	public function testCrashAfterSwapIsCompletedLater(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->uploadOnly();

		$this->injectFault('evict.after_rename');
		$this->evictOnly();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame(FileState::CACHED, Server::get(FileIndex::class)->get($file->getId())?->state, 'Bookkeeping did not happen');
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());

		$this->injectFault('');
		$this->evictOnly();
		self::assertSame(FileState::COLD, Server::get(FileIndex::class)->get($file->getId())?->state);
	}

	public function testCrashDuringRecallLeavesPlaceholder(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();

		$this->injectFault('recall.downloaded');
		$outcome = Server::get(RecallService::class)->recallFile($file->getId(), false);
		self::assertFalse($outcome->isDone());
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$this->assertNoTempFiles(dirname($this->physicalPath($file)));

		$this->injectFault('');
		self::assertTrue(Server::get(RecallService::class)->recallFile($file->getId(), false)->isDone());
		self::assertSame($content, file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
	}

	public function testLostDatabaseIndexIsHarmless(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();

		// Simulate a database restored from before the file was tiered.
		$db = Server::get(IDBConnection::class);
		$db->getQueryBuilder()->delete('nctier_files')->executeStatement();
		$db->getQueryBuilder()->delete('nctier_objects')->executeStatement();

		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/copy.jpg');
		self::assertSame($content, $this->file($uid, 'copy.jpg')->getContent());
		self::assertTrue(Server::get(RecallService::class)->recallFile($file->getId(), false)->isDone());
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	/**
	 * While the NAS is offline nothing that needs it runs; once it is back,
	 * everything resumes where it stopped (design §10.1).
	 */
	public function testEverythingThatNeedsTheNasPausesAndResumes(): void {
		$this->settings->set('gc_retention_days', '0');
		$this->settings->set('remote_trash_days', '1');
		$uid = $this->createUser();
		$this->coldFile($uid, 'cold.jpg', $content = self::randomContent(200_000));
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		$hot = $this->writeFile($uid, 'hot.jpg', self::randomContent(200_000));
		$this->age($hot);
		$queue = Server::get(\OCA\NcTier\Db\RecallQueue::class);
		$queue->request($this->file($uid, 'cold.jpg')->getId(), time());
		$this->sweepAndCollect();
		$online = $this->stores->config();

		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();
		try {
			$runner = Server::get(\OCA\NcTier\Service\TieringRunner::class);
			self::assertStringContainsString('unreachable', (string)$runner->runUploads(new \OCA\NcTier\Service\RunOptions(false, true))->notRun);
			self::assertTrue($this->stores->isMarkedDown(), 'The circuit breaker is open');
			self::assertNotNull($runner->runEvictions(new \OCA\NcTier\Service\RunOptions(false, true))->notRun);
			$this->runJob(\OCA\NcTier\BackgroundJob\RecallJob::class);
			self::assertSame(0, $queue->attempts($this->file($uid, 'cold.jpg')->getId()), 'Recalls wait');
			usleep(1_100_000);
			[, $gc] = Server::get(\OCA\NcTier\Service\Maintenance::class)->sweepAndCollect(true, false);
			self::assertStringContainsString('not usable', (string)$gc?->notRun, 'Nothing is deleted');
		} finally {
			$this->stores->saveConfig($online);
			$this->stores->markUp();
		}
		$this->assertNotPlaceholder($this->file($uid, 'hot.jpg'));
		self::assertFileExists($this->objectPath($gone));

		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'hot.jpg'));
		$this->runJob(\OCA\NcTier\BackgroundJob\RecallJob::class);
		self::assertSame($content, file_get_contents($this->physicalPath($this->file($uid, 'cold.jpg'))));
		[, $gc] = $this->sweepAndCollect();
		self::assertSame(1, $gc->trashed);
	}

	/**
	 * After a failure the circuit breaker makes further requests fail at
	 * once, without waiting for the NAS; a successful health check closes it.
	 */
	/**
	 * The NAS goes away in the middle of a run: the run stops at the first
	 * file that finds it gone and trips the breaker, instead of waiting for
	 * the same timeout with every other file. Uploads and evictions alike.
	 */
	public function testARunStopsWhenTheNasGoesAwayInTheMiddle(): void {
		$uid = $this->createUser();
		foreach (['a', 'b', 'c'] as $name) {
			$this->age($this->writeFile($uid, $name . '.jpg', self::randomContent(150_000)));
		}
		$runner = Server::get(\OCA\NcTier\Service\TieringRunner::class);
		$options = new \OCA\NcTier\Service\RunOptions(false, true, $uid);

		\OCA\NcTier\Service\FaultInjector::onNext('upload.before', fn () => $this->takeTheNasAway());
		try {
			$uploads = $runner->runUploads($options);
		} finally {
			$this->bringTheNasBack();
		}
		self::assertSame([Outcome::FAILED => 1], $uploads->counts, 'Only the first file tried');
		self::assertNotNull($uploads->stopped);
		self::assertTrue($this->stores->isMarkedDown());

		$this->stores->markUp();
		$this->uploadOnly();
		\OCA\NcTier\Service\FaultInjector::onNext('evict.temp_created', fn () => $this->takeTheNasAway());
		try {
			$evictions = $runner->runEvictions($options);
		} finally {
			$this->bringTheNasBack();
		}
		self::assertSame([Outcome::DONE => 1, Outcome::FAILED => 1], $evictions->counts, 'The file after the one that went cold stops the run');
		self::assertNotNull($evictions->stopped);
		self::assertTrue($this->stores->isMarkedDown());

		$this->stores->markUp();
		$this->tier();
		foreach (['a', 'b', 'c'] as $name) {
			$this->assertPlaceholder($this->file($uid, $name . '.jpg'));
		}
	}

	/** The NAS is gone, and nothing can be created where it was mounted. */
	private function takeTheNasAway(): void {
		rename($this->storeDir, $this->storeDir . '.away');
		touch($this->storeDir);
	}

	private function bringTheNasBack(): void {
		if (is_file($this->storeDir)) {
			unlink($this->storeDir);
			rename($this->storeDir . '.away', $this->storeDir);
		}
	}

	public function testCircuitBreakerOpensOnFailureAndClosesWhenTheNasAnswers(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg', $content = self::randomContent(200_000));
		$fileId = $this->file($uid, 'a.jpg')->getId();
		$online = $this->stores->config();
		$recall = Server::get(RecallService::class);

		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();
		self::assertNull($this->stores->offlineSince());
		self::assertFalse($recall->recallFile($fileId, false)->isDone());
		self::assertTrue($this->stores->isMarkedDown());
		self::assertEqualsWithDelta(time(), $this->stores->offlineSince(), 60, 'The outage is recorded, for what users see');

		// The NAS is back, but until a check confirms it, requests fail fast.
		$this->stores->saveConfig($online);
		$outcome = $recall->recallFile($fileId, false);
		self::assertFalse($outcome->isDone());
		self::assertStringContainsString('offline', (string)$outcome->reason);

		$this->runJob(\OCA\NcTier\BackgroundJob\HealthJob::class);
		self::assertFalse($this->stores->isMarkedDown(), 'A successful health check closes the breaker');
		self::assertNull($this->stores->offlineSince(), 'and ends the outage');
		self::assertTrue($recall->recallFile($fileId, false)->isDone());
		self::assertSame($content, file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
	}

	/**
	 * A cold file that opens ends an outage that nobody has seen end yet:
	 * without a shared cache, the web server learns of a NAS that is back
	 * only that way, or from the connection test of the admin page.
	 */
	public function testAColdFileThatOpensEndsTheOutage(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg', $content = self::randomContent(200_000));
		// Recorded by another process, whose breaker has closed again.
		$this->settings->set('offline_since', (string)(time() - 600));
		self::assertNotNull($this->stores->offlineSince());

		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
		self::assertNull($this->stores->offlineSince());
	}

	private function tryRead(string $uid, string $path): ?string {
		try {
			$data = $this->file($uid, $path)->getContent();
			return is_string($data) ? $data : null;
		} catch (\Throwable) {
			return null;
		}
	}
}

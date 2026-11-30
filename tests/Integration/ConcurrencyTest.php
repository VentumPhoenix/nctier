<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\LeaseRepository;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Service\FaultInjector;
use OCA\NcTier\Service\JobLock;
use OCA\NcTier\Service\Maintenance;
use OCA\NcTier\Service\Outcome;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\SweepService;
use OCA\NcTier\Service\TieringRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Things happening at the same time (design §7.2, §9.3, §10.2). Fault-point
 * hooks make the other party act at exactly the critical moment.
 */
final class ConcurrencyTest extends IntegrationTestCase {
	/** @var resource|null */
	private $handle = null;

	protected function tearDown(): void {
		if (is_resource($this->handle)) {
			fclose($this->handle);
		}
		parent::tearDown();
	}

	/**
	 * A file that somebody has open cannot be swapped: the exclusive lock
	 * fails, the eviction gives up for this run, and the reader gets every
	 * byte (design §7.2 step 5).
	 */
	public function testEvictionSkipsAFileThatIsBeingRead(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->uploadOnly();

		FaultInjector::onNext('evict.temp_created', function () use ($uid): void {
			$this->handle = $this->file($uid, 'a.jpg')->fopen('r');
		});
		$report = $this->evictOnly();

		self::assertSame(1, $report->counts[Outcome::BUSY] ?? 0, 'The eviction must give up');
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		$this->assertNoTempFiles(dirname($this->physicalPath($file)));
		self::assertTrue($content === stream_get_contents($this->handle), 'The reader must get every byte');
		fclose($this->handle);

		$this->evictOnly();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	/**
	 * A writer that ignores Nextcloud's locks (a tool working on the data
	 * directory directly) writes to the file right around the swap. Its data
	 * lands in the old file, which the eviction still holds open: it is put
	 * back (design §7.2 step 6).
	 */
	public function testWriteAroundTheSwapByAWriterThatIgnoresLocksIsKept(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->uploadOnly();
		$physical = $this->physicalPath($file);

		FaultInjector::onNext('evict.before_rename', function () use ($physical): void {
			$this->handle = fopen($physical, 'r+b');
		});
		FaultInjector::onNext('evict.swapped', function (): void {
			fseek($this->handle, 0, SEEK_END);
			fwrite($this->handle, 'written around the swap');
			fflush($this->handle);
		});
		$report = $this->evictOnly();

		self::assertSame(1, $report->counts[Outcome::BUSY] ?? 0, 'The eviction must give up');
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertTrue($content . 'written around the swap' === file_get_contents($physical), 'The late write must survive');
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()), 'The file is hot again');
		self::assertSame([], glob(dirname($physical) . '/.*nctier-restore*') ?: [], 'The restore went through');
	}

	public function testSweepRemovesStaleTemporaryFilesButNeverRestoredContent(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', 'x');
		$dir = dirname($this->physicalPath($file));
		$stale = PlaceholderFile::tempPathFor($dir . '/old.jpg');
		$fresh = PlaceholderFile::tempPathFor($dir . '/new.jpg');
		$restored = PlaceholderFile::restorePathFor($dir . '/saved.jpg');
		foreach ([$stale, $fresh, $restored] as $path) {
			file_put_contents($path, 'leftover');
		}
		touch($stale, time() - 2 * 86400);
		touch($restored, time() - 30 * 86400);

		$sweep = Server::get(SweepService::class)->sweep();

		self::assertFileDoesNotExist($stale, 'A temporary file older than a day is removed');
		self::assertFileExists($fresh, 'A recent one may still be in use');
		self::assertFileExists($restored, 'Content saved from a concurrent writer is never removed automatically');
		self::assertGreaterThanOrEqual(1, $sweep->tempFilesRemoved);
		// ... but reported, for an administrator to put back.
		self::assertContains($restored, $sweep->restored);
		self::assertArrayHasKey('restored-content', Server::get(\OCA\NcTier\Service\HealthService::class)->problems(false));
		unlink($restored);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function gcMoments(): array {
		return [
			'before trashing starts' => ['gc.candidate'],
			'while it is being trashed' => ['gc.before_trash'],
		];
	}

	/**
	 * An object becomes unreferenced, and right when garbage collection is
	 * about to trash it, a placeholder for it comes back (from a backup) and
	 * is copied. The copy must win (design §9.3, §9.4).
	 */
	#[DataProvider('gcMoments')]
	public function testCopyMadeWhileGarbageCollectionTrashesTheObjectWins(string $moment): void {
		$this->settings->set('gc_retention_days', '0');
		$this->settings->set('remote_trash_days', '1');
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$placeholder = $this->coldFile($uid, 'gone.jpg', $content);
		$backup = (string)file_get_contents($this->physicalPath($this->file($uid, 'gone.jpg')));
		$this->deletePermanently($uid, 'gone.jpg');
		$this->sweepAndCollect();

		FaultInjector::onNext($moment, function () use ($uid, $backup): void {
			$folder = $this->userFolder($uid);
			file_put_contents($folder->getStorage()->getLocalFile($folder->getInternalPath()) . '/back.jpg', $backup);
			$this->scanFiles($uid);
			$this->file($uid, 'back.jpg')->copy($folder->getPath() . '/copy.jpg');
		});
		$this->sweepAndCollect();

		$row = Server::get(ObjectRepository::class)->findByKey($placeholder->storeId, $placeholder->objectKey);
		self::assertSame(ObjectState::PRESENT, $row?->state);
		self::assertFileExists($this->objectPath($placeholder));
		self::assertSame($content, $this->file($uid, 'copy.jpg')->getContent());
		self::assertSame($content, $this->file($uid, 'back.jpg')->getContent());
	}

	/**
	 * Cron, a background worker and occ may start the same job at once. A
	 * lease in the database lets only one of them work (design §10.2).
	 */
	public function testOverlappingRunsOfTheSameJobNeverWorkAtOnce(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		$other = new JobLock(Server::get(LeaseRepository::class), Server::get(ITimeFactory::class));
		$runner = Server::get(TieringRunner::class);

		foreach (['tier', 'evict', SweepService::LEASE] as $lease) {
			self::assertTrue($other->acquire($lease, 600));
		}
		try {
			self::assertStringContainsString('another', (string)$runner->runUploads(new RunOptions(false, true))->notRun);
			self::assertStringContainsString('another', (string)$runner->runEvictions(new RunOptions(false, true))->notRun);
			[$sweep] = Server::get(Maintenance::class)->sweepAndCollect(true, false);
			self::assertStringContainsString('another', (string)$sweep->notRun);
			// Also from another process.
			self::assertStringContainsString('not run', $this->occ('nctier:tier', '--force'));
		} finally {
			foreach (['tier', 'evict', SweepService::LEASE] as $lease) {
				$other->release($lease);
			}
		}

		// A holder that crashed does not block for ever: its lease expires.
		self::assertTrue($other->acquire('tier', 1));
		sleep(2);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}
}

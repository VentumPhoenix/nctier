<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Command\StoreInit;
use OCA\NcTier\Command\StoreTest;
use OCA\NcTier\Command\Sweep;
use OCA\NcTier\Controller\AdminController;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Service\AuditService;
use OCA\NcTier\Service\HealthService;
use OCA\NcTier\Service\ManifestService;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\TieringRunner;
use OCA\NcTier\Store\StoreConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Which store nctier may use and write to (design §5.2, §9.6), and the ways
 * out when the store's identity is in doubt: a NAS at a new address, a lost
 * configuration, a false clone alarm, a deliberate read-only clone and the
 * "never delete" switch.
 */
final class StoreOwnershipTest extends IntegrationTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->settings->set('gc_retention_days', '0');
		$this->settings->set('remote_trash_days', '1');
	}

	public function testNasAtANewAddressIsTakenBackByItsMarker(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$storeId = $this->settings->storeId();

		$moved = $this->storeDir . '-moved';
		rename($this->storeDir, $moved);
		$this->storeDir = $moved;
		self::assertFalse($this->file($uid, 'a.jpg')->getStorage()->fopen($file->getInternalPath(), 'r'), 'At the old address the file cannot be read');

		$this->stores->saveConfig(new StoreConfig('local', ['path' => $moved]));
		$this->stores->markUp();
		$tester = new CommandTester(Server::get(StoreInit::class));
		self::assertSame(0, $tester->execute([]), $tester->getDisplay());
		self::assertSame($storeId, $this->settings->storeId(), 'The same store, at a new address');

		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
		$new = $this->writeFile($uid, 'b.jpg', self::randomContent(200_000));
		$this->age($new);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'b.jpg'));
	}

	public function testStoreIsAdoptedAfterTheConfigurationWasLost(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$storeId = $this->settings->storeId();
		// The app configuration is restored from a backup older than the store.
		$this->settings->setStoreId(null);

		$tester = new CommandTester(Server::get(StoreInit::class));
		self::assertSame(1, $tester->execute([]), 'Without --adopt, an existing store is never taken over');
		self::assertStringContainsString('this Nextcloud instance under a different configuration', $tester->getDisplay());
		self::assertSame(0, $tester->execute(['--adopt' => true]), $tester->getDisplay());
		self::assertSame($storeId, $this->settings->storeId());
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	public function testAdoptNeverTakesOverTheStoreOfAnotherInstance(): void {
		file_put_contents($this->storeDir . '/nctier.json', json_encode(['format' => 'nctier-store', 'version' => 1, 'storeId' => '11111111-2222-4333-8444-555555555555', 'instanceId' => 'someone-else']));
		$this->settings->setStoreId(null);

		$tester = new CommandTester(Server::get(StoreInit::class));
		self::assertSame(1, $tester->execute(['--adopt' => true]));
		self::assertStringContainsString('another Nextcloud instance', $tester->getDisplay());
		self::assertNull($this->settings->storeId());
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function markerChanges(): array {
		return ['marker removed' => ['remove'], 'marker of another store' => ['replace']];
	}

	/**
	 * Somebody empties the store directory or points the share at another
	 * store: nothing may be written or deleted until the marker matches again.
	 */
	#[DataProvider('markerChanges')]
	public function testChangedMarkerStopsTieringAndDeletion(string $change): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'kept.jpg');
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		$this->sweepAndCollect();
		$waiting = $this->writeFile($uid, 'waiting.jpg', self::randomContent(200_000));
		$this->age($waiting);
		$marker = $this->storeDir . '/nctier.json';
		$original = (string)file_get_contents($marker);

		if ($change === 'remove') {
			unlink($marker);
		} else {
			$data = json_decode($original, true);
			$data['storeId'] = '99999999-8888-4777-8666-555555555555';
			file_put_contents($marker, json_encode($data));
		}

		self::assertArrayHasKey('store-identity', Server::get(HealthService::class)->problems(true));
		self::assertStringContainsString('marker', (string)Server::get(TieringRunner::class)->runUploads(new RunOptions(false, true))->notRun);
		[, $gc] = $this->sweepAndCollect();
		self::assertStringContainsString('marker', (string)$gc->notRun);
		self::assertFileExists($this->objectPath($gone), 'Nothing may be deleted while the marker does not match');
		$this->assertNotPlaceholder($this->file($uid, 'waiting.jpg'));

		file_put_contents($marker, $original);
		self::assertArrayNotHasKey('store-identity', Server::get(HealthService::class)->problems(true));
		[, $gc] = $this->sweepAndCollect();
		self::assertSame(1, $gc->trashed);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'waiting.jpg'));
	}

	/**
	 * After a database restore the instance no longer knows the heartbeat
	 * nonce it wrote, which looks exactly like a clone (design §9.6).
	 */
	public function testConfirmInstanceEndsAFalseCloneAlarm(): void {
		$uid = $this->createUser();
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		[, $gc] = $this->sweepAndCollect();
		self::assertNull($gc->notRun);
		$this->settings->set('heartbeat_nonce', 'from-the-restored-database');

		[, $gc] = $this->sweepAndCollect();
		self::assertStringContainsString('Another Nextcloud instance', (string)$gc->notRun);
		self::assertFileExists($this->objectPath($gone));

		usleep(1_100_000);
		$tester = new CommandTester(Server::get(Sweep::class));
		self::assertSame(0, $tester->execute(['--confirm-instance' => true, '--gc' => true]), $tester->getDisplay());
		self::assertStringContainsString('Confirmed', $tester->getDisplay());
		self::assertSame(ObjectState::TRASHED, $this->objectState($gone));
	}

	/**
	 * A deliberate clone (staging) shares the production store. It may read,
	 * but any write would disturb production: a heartbeat would stop
	 * production's garbage collection, a manifest would replace production's
	 * disaster-recovery list.
	 */
	public function testReadOnlyStoreIsNeverWrittenTo(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$cold = $this->writeFile($uid, 'cold.jpg', $content);
		$this->age($cold);
		$this->tier();
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		$hot = $this->writeFile($uid, 'hot.jpg', self::randomContent(200_000));
		$this->age($hot);
		// Production has written a heartbeat and a manifest.
		$this->sweepAndCollect();
		Server::get(ManifestService::class)->write();

		$this->settings->set('read_only_store', 'yes');
		$before = $this->storeContents();

		$runner = Server::get(TieringRunner::class);
		self::assertStringContainsString('read-only', (string)$runner->runUploads(new RunOptions(false, true))->notRun);
		self::assertStringContainsString('read-only', (string)$runner->runEvictions(new RunOptions(false, true))->notRun);
		for ($i = 0; $i < 2; $i++) {
			[, $gc] = $this->sweepAndCollect();
			self::assertStringContainsString('read-only', (string)$gc->notRun);
		}
		self::assertSame(0, Server::get(ManifestService::class)->write());
		Server::get(AuditService::class)->audit();
		$storeTest = new CommandTester(Server::get(StoreTest::class));
		self::assertSame(0, $storeTest->execute([]), $storeTest->getDisplay());
		self::assertStringContainsString('read-only', $storeTest->getDisplay());
		self::assertTrue(Server::get(AdminController::class)->testStore()->getData()['ok']);
		$sweep = new CommandTester(Server::get(Sweep::class));
		self::assertSame(1, $sweep->execute(['--confirm-instance' => true]));
		self::assertStringContainsString('read-only', $sweep->getDisplay());

		// Reading and bringing files back only read from the store.
		self::assertSame($content, $this->file($uid, 'cold.jpg')->getContent());
		self::assertTrue(Server::get(RecallService::class)->recallFile($cold->getId(), false)->isDone());

		self::assertSame($before, $this->storeContents(), 'A read-only store must not change at all');
		$this->assertNotPlaceholder($this->file($uid, 'hot.jpg'));
		self::assertFileExists($this->objectPath($gone));
	}

	/**
	 * "Never delete" stops all deletions, but bringing an object back from
	 * the remote trash is not a deletion: it must still happen.
	 */
	public function testNeverDeleteKeepsEveryObjectButStillRestores(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$gone = $this->coldFile($uid, 'gone.jpg', $content);
		$backup = (string)file_get_contents($this->physicalPath($this->file($uid, 'gone.jpg')));
		$this->deletePermanently($uid, 'gone.jpg');
		$this->sweepAndCollect();
		[, $gc] = $this->sweepAndCollect();
		self::assertSame(1, $gc->trashed);

		$this->settings->set('never_delete', 'yes');
		$this->settings->set('remote_trash_days', '0');
		for ($i = 0; $i < 2; $i++) {
			[, $gc] = $this->sweepAndCollect();
			self::assertStringContainsString('never delete', (string)$gc->notRun);
			self::assertSame(0, $gc->purged);
		}
		self::assertSame(ObjectState::TRASHED, $this->objectState($gone), 'Still in the remote trash, not purged');

		// The file comes back from a backup of the server.
		$this->restoreRawFile($uid, 'restored.jpg', $backup);
		[, $gc] = $this->sweepAndCollect();
		self::assertSame(1, $gc->restored, 'Restoring is not deleting');
		self::assertSame(ObjectState::PRESENT, $this->objectState($gone));
		self::assertSame($content, $this->file($uid, 'restored.jpg')->getContent());
	}

	private function objectState(Placeholder $placeholder): int {
		$row = Server::get(ObjectRepository::class)->findByKey($placeholder->storeId, $placeholder->objectKey);
		self::assertNotNull($row);
		return $row->state;
	}

	/**
	 * Put bytes into a user's files folder outside Nextcloud and scan them in,
	 * as when an administrator restores a file from a backup.
	 */
	private function restoreRawFile(string $uid, string $name, string $bytes): void {
		$folder = $this->userFolder($uid);
		$physical = $folder->getStorage()->getLocalFile($folder->getInternalPath());
		file_put_contents($physical . '/' . $name, $bytes);
		$scanner = new \OC\Files\Utils\Scanner($uid, Server::get(IDBConnection::class), Server::get(\OCP\EventDispatcher\IEventDispatcher::class), Server::get(\Psr\Log\LoggerInterface::class));
		$scanner->scan('/' . $uid . '/files');
	}

	/**
	 * @return array<string, string> every file and directory of the store, with a hash of each file
	 */
	private function storeContents(): array {
		$contents = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->storeDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
		foreach ($iterator as $entry) {
			/** @var \SplFileInfo $entry */
			$contents[substr($entry->getPathname(), strlen($this->storeDir) + 1)] = $entry->isDir() ? 'directory' : (string)hash_file('sha256', $entry->getPathname());
		}
		ksort($contents);
		return $contents;
	}
}

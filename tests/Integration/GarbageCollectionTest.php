<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Service\AuditService;
use OCA\NcTier\Service\GcReport;
use OCA\NcTier\Service\Maintenance;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\SweepReport;
use OCA\NcTier\Service\TieringRunner;
use OCA\NcTier\Store\ObjectPaths;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * The only code path that deletes data from the store (design §9).
 */
final class GarbageCollectionTest extends IntegrationTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->settings->set('gc_retention_days', '0');
		$this->settings->set('remote_trash_days', '1');
	}

	public function testObjectOfDeletedFileIsTrashedOnlyAfterTwoSweepsThenPurged(): void {
		$uid = $this->createUser();
		$placeholder = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');

		[$sweep, $gc] = $this->sweepAndCollect();
		self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
		self::assertSame(0, $gc->trashed, 'One sweep alone must never lead to deletion');
		self::assertFileExists($this->objectPath($placeholder));

		[, $gc] = $this->sweepAndCollect();
		self::assertSame(1, $gc->trashed);
		self::assertFileDoesNotExist($this->objectPath($placeholder));
		self::assertFileExists($this->trashPath($placeholder));
		self::assertSame(ObjectState::TRASHED, $this->object($placeholder)->state);

		$this->settings->set('remote_trash_days', '0');
		[, $gc] = $this->sweepAndCollect();
		self::assertSame(1, $gc->purged);
		self::assertFileDoesNotExist($this->trashPath($placeholder));
		self::assertSame(ObjectState::DELETED, $this->object($placeholder)->state);
	}

	public function testReferencedObjectsAreNeverTrashed(): void {
		$uid = $this->createUser();
		$this->loginAsUser($uid);
		$kept = $this->coldFile($uid, 'kept.jpg', $keptContent = self::randomContent(200_000));
		$inTrash = $this->coldFile($uid, 'in-trash.jpg');
		$versioned = $this->coldFile($uid, 'versioned.jpg');
		$copied = $this->coldFile($uid, 'original.jpg', $copiedContent = self::randomContent(200_000));

		$this->file($uid, 'in-trash.jpg')->delete();
		$this->file($uid, 'versioned.jpg')->putContent('new content keeps the old one as a version');
		$this->file($uid, 'original.jpg')->copy($this->userFolder($uid)->getPath() . '/copy.jpg');
		$this->deletePermanently($uid, 'original.jpg');

		for ($i = 0; $i < 3; $i++) {
			[$sweep, $gc] = $this->sweepAndCollect();
			self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
			self::assertSame(0, $gc->trashed, 'Nothing here is unreferenced');
		}
		foreach ([$kept, $inTrash, $versioned, $copied] as $placeholder) {
			self::assertFileExists($this->objectPath($placeholder));
			self::assertSame(ObjectState::PRESENT, $this->object($placeholder)->state);
		}
		self::assertSame($keptContent, $this->file($uid, 'kept.jpg')->getContent());
		self::assertSame($copiedContent, $this->file($uid, 'copy.jpg')->getContent());
	}

	public function testRecalledCopyKeepsItsObject(): void {
		$uid = $this->createUser();
		$placeholder = $this->coldFile($uid, 'recalled.jpg');
		self::assertTrue(Server::get(RecallService::class)->recallFile($this->file($uid, 'recalled.jpg')->getId(), false)->isDone());

		for ($i = 0; $i < 3; $i++) {
			[, $gc] = $this->sweepAndCollect();
			self::assertSame(0, $gc->trashed, 'A cached file will be evicted again without upload; its object must stay');
		}
		self::assertFileExists($this->objectPath($placeholder));
	}

	public function testRetentionPeriodIsRespected(): void {
		$this->settings->set('gc_retention_days', '30');
		$uid = $this->createUser();
		$placeholder = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');

		for ($i = 0; $i < 3; $i++) {
			[, $gc] = $this->sweepAndCollect();
			self::assertSame(0, $gc->trashed);
		}
		self::assertFileExists($this->objectPath($placeholder));
	}

	public function testDamagedPlaceholderSuspendsGarbageCollection(): void {
		$uid = $this->createUser();
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		$this->coldFile($uid, 'damaged.jpg');
		$physical = $this->physicalPath($this->file($uid, 'damaged.jpg'));
		$handle = fopen($physical, 'r+b');
		fseek($handle, 500);
		fwrite($handle, '#');
		fclose($handle);

		for ($i = 0; $i < 3; $i++) {
			[$sweep, $gc] = $this->sweepAndCollect();
			self::assertFalse($sweep->isComplete());
			self::assertNotNull($gc->notRun);
		}
		self::assertFileExists($this->objectPath($gone));
	}

	public function testPlaceholderRestoredFromBackupBringsItsObjectBack(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$placeholder = $this->coldFile($uid, 'photo.jpg', $content);
		$backup = file_get_contents($this->physicalPath($this->file($uid, 'photo.jpg')));
		$this->deletePermanently($uid, 'photo.jpg');
		$this->sweepAndCollect();
		[, $gc] = $this->sweepAndCollect();
		self::assertSame(1, $gc->trashed);

		// An administrator restores the file from a backup of the server.
		$userFiles = dirname($this->physicalPathOfFolder($uid)) . '/files';
		file_put_contents($userFiles . '/restored.jpg', $backup);
		$scanner = new \OC\Files\Utils\Scanner($uid, Server::get(IDBConnection::class), Server::get(IEventDispatcher::class), Server::get(LoggerInterface::class));
		$scanner->scan('/' . $uid . '/files');

		[$sweep, $gc] = $this->sweepAndCollect();
		self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
		self::assertSame(1, $gc->restored);
		self::assertFileExists($this->objectPath($placeholder));
		self::assertSame($content, $this->file($uid, 'restored.jpg')->getContent());
	}

	public function testAuditFindsMissingObjectsAndSuspendsGarbageCollection(): void {
		$uid = $this->createUser();
		$missing = $this->coldFile($uid, 'missing.jpg');
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		$saved = $this->objectPath($missing) . '.saved';
		rename($this->objectPath($missing), $saved);

		$report = Server::get(AuditService::class)->audit();
		self::assertCount(1, $report->problems, implode("
", $report->problems));
		self::assertSame(ObjectState::MISSING, $this->object($missing)->state);

		$this->sweepAndCollect();
		[, $gc] = $this->sweepAndCollect();
		self::assertNotNull($gc->notRun, 'Garbage collection must not run while objects are missing');
		self::assertFileExists($this->objectPath($gone));

		rename($saved, $this->objectPath($missing));
		$report = Server::get(AuditService::class)->audit();
		self::assertSame([], $report->problems);
		self::assertSame(1, $report->foundAgain);
		[, $gc] = $this->sweepAndCollect();
		self::assertNull($gc->notRun);
	}

	public function testTieringPausesWhileObjectsAreMissing(): void {
		$uid = $this->createUser();
		$missing = $this->coldFile($uid, 'missing.jpg');
		$waiting = $this->writeFile($uid, 'waiting.jpg', self::randomContent(150_000));
		$this->age($waiting);
		$saved = $this->objectPath($missing) . '.saved';
		rename($this->objectPath($missing), $saved);
		Server::get(AuditService::class)->audit();

		// Not even --force moves files to a store that lost data.
		$runner = Server::get(TieringRunner::class);
		$uploads = $runner->runUploads(new RunOptions(false, true));
		self::assertStringContainsString('missing', (string)$uploads->notRun);
		$evictions = $runner->runEvictions(new RunOptions(false, true));
		self::assertStringContainsString('missing', (string)$evictions->notRun);
		$this->assertNotPlaceholder($this->file($uid, 'waiting.jpg'));
		// A dry run changes nothing and still reports.
		self::assertNull($runner->runUploads(new RunOptions(true, true))->notRun);

		rename($saved, $this->objectPath($missing));
		self::assertSame(1, Server::get(AuditService::class)->audit()->foundAgain);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'waiting.jpg'));
	}

	public function testLostObjectIsForgottenOnlyOnceNothingRefersToIt(): void {
		$uid = $this->createUser();
		$this->loginAsUser($uid);
		$lost = $this->coldFile($uid, 'lost.jpg');
		unlink($this->objectPath($lost));

		$audit = Server::get(AuditService::class);
		$report = $audit->audit();
		self::assertSame([$uid . '/files/lost.jpg'], $report->affectedFiles[$lost->objectKey]);

		// The file still exists.
		$this->sweepAndCollect();
		$result = $audit->forgetLost();
		self::assertSame([], $result['forgotten']);
		self::assertArrayHasKey($lost->objectKey, $result['kept']);

		// In the trash bin, its placeholder still refers to the object.
		$this->file($uid, 'lost.jpg')->delete();
		$this->sweepAndCollect();
		self::assertSame([], $audit->forgetLost()['forgotten']);

		$user = Server::get(\OCP\IUserManager::class)->get($uid);
		$trash = Server::get(\OCA\Files_Trashbin\Trash\ITrashManager::class);
		foreach ($trash->listTrashRoot($user) as $item) {
			$trash->removeItem($item);
		}
		// The latest sweep still saw the placeholder: evidence from a new sweep is needed.
		self::assertSame([], $audit->forgetLost()['forgotten']);

		[$sweep, $gc] = $this->sweepAndCollect();
		self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
		self::assertNotNull($gc->notRun, 'Garbage collection stays suspended until the loss is acknowledged');
		$result = $audit->forgetLost();
		self::assertSame([$lost->objectKey], $result['forgotten']);
		self::assertSame(ObjectState::DELETED, $this->object($lost)->state);

		[, $gc] = $this->sweepAndCollect();
		self::assertNull($gc->notRun);
		self::assertNull(Server::get(TieringRunner::class)->runUploads(new RunOptions(false, true))->notRun);
	}

	public function testSecondInstanceWithSameIdentitySuspendsGarbageCollection(): void {
		$uid = $this->createUser();
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		[, $gc] = $this->sweepAndCollect();
		self::assertNull($gc->notRun);

		// A clone of this instance writes its own heartbeat.
		$instance = preg_replace('/[^A-Za-z0-9_-]/', '', Server::get(IConfig::class)->getSystemValueString('instanceid'));
		file_put_contents($this->storeDir . '/instances/' . $instance . '.json', json_encode(['nonce' => 'not-ours', 'at' => gmdate('c'), 'host' => 'clone']));

		[, $gc] = $this->sweepAndCollect();
		self::assertNotNull($gc->notRun);
		self::assertStringContainsString('Another Nextcloud instance', (string)$gc->notRun);
		self::assertFileExists($this->objectPath($gone));
	}

	public function testLostDatabaseRowsAreRebuiltBySweep(): void {
		$uid = $this->createUser();
		$placeholder = $this->coldFile($uid, 'a.jpg');
		$db = Server::get(IDBConnection::class);
		$db->getQueryBuilder()->delete('nctier_files')->executeStatement();
		$db->getQueryBuilder()->delete('nctier_objects')->executeStatement();

		[$sweep] = $this->sweepAndCollect();
		self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
		self::assertSame(ObjectState::PRESENT, $this->object($placeholder)->state);
		for ($i = 0; $i < 2; $i++) {
			[, $gc] = $this->sweepAndCollect();
			self::assertSame(0, $gc->trashed);
		}
	}

	/**
	 * @return array{0: SweepReport, 1: GcReport}
	 */
	private function sweepAndCollect(): array {
		// Timestamps have one-second resolution, and the rules deliberately
		// treat "same second" as "cannot tell which came first" (keep).
		usleep(1_100_000);
		[$sweep, $gc] = Server::get(Maintenance::class)->sweepAndCollect(true, false);
		self::assertNull($sweep->notRun, (string)$sweep->notRun);
		self::assertNotNull($gc);
		self::assertSame([], $gc->errors, 'Garbage collection errors');
		return [$sweep, $gc];
	}

	private function coldFile(string $uid, string $path, ?string $content = null): Placeholder {
		$file = $this->writeFile($uid, $path, $content ?? self::randomContent(150_000));
		$this->age($file);
		$this->tier();
		return $this->assertPlaceholder($this->file($uid, $path));
	}

	/**
	 * Delete a file and remove exactly that item from the trash bin.
	 */
	private function deletePermanently(string $uid, string $path): void {
		$this->loginAsUser($uid);
		$this->file($uid, $path)->delete();
		$user = Server::get(\OCP\IUserManager::class)->get($uid);
		$trash = Server::get(\OCA\Files_Trashbin\Trash\ITrashManager::class);
		$items = array_values(array_filter($trash->listTrashRoot($user), static fn ($item): bool => $item->getName() === basename($path)));
		self::assertCount(1, $items, 'Expected exactly one trash item for ' . $path);
		$trash->removeItem($items[0]);
		self::assertFalse($this->userFolder($uid)->nodeExists($path));
	}

	private function object(Placeholder $placeholder): \OCA\NcTier\Db\ObjectRow {
		$row = Server::get(ObjectRepository::class)->findByKey($placeholder->storeId, $placeholder->objectKey);
		self::assertNotNull($row);
		return $row;
	}

	private function trashPath(Placeholder $placeholder): string {
		return $this->storeDir . '/' . ObjectPaths::trashed($placeholder->objectKey, gmdate('Y-m-d'));
	}

	private function physicalPathOfFolder(string $uid): string {
		$folder = $this->userFolder($uid);
		return $folder->getStorage()->getLocalFile($folder->getInternalPath());
	}
}

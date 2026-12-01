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
use OCA\NcTier\Service\FaultInjector;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\TieringRunner;
use OCA\NcTier\Store\ObjectPaths;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;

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

	/**
	 * Timestamps have one-second resolution. A reference made in the same
	 * second as the object was last found unreferenced may have come after
	 * it: the object is kept (design §9.1). The check is the conditional
	 * update that starts trashing, so it holds against a race too.
	 */
	public function testReferenceInTheSameSecondKeepsTheObject(): void {
		$uid = $this->createUser();
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		$this->sweepAndCollect();
		$row = $this->object($gone);

		\OCA\NcTier\Service\FaultInjector::onNext('gc.candidate', function () use ($gone): void {
			$object = $this->object($gone);
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->update('nctier_objects')
				->set('last_ref_at', $qb->createNamedParameter((int)$object->unreferencedSince, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($object->id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->executeStatement();
		});
		[, $gc] = $this->sweepAndCollect();

		self::assertSame(0, $gc->trashed, 'Same second: the order is unknown, so the object stays');
		self::assertSame(ObjectState::PRESENT, $this->object($gone)->state);
		self::assertFileExists($this->objectPath($gone));
		self::assertNotNull($row->unreferencedSince);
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
		$this->scanFiles($uid);

		[$sweep, $gc] = $this->sweepAndCollect();
		self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
		self::assertSame(1, $gc->restored);
		self::assertFileExists($this->objectPath($placeholder));
		self::assertSame($content, $this->file($uid, 'restored.jpg')->getContent());
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('action')->from('nctier_log')
			->where($qb->expr()->eq('object_id', $qb->createNamedParameter($this->object($placeholder)->id)))
			->andWhere($qb->expr()->eq('action', $qb->createNamedParameter('restored-from-trash')));
		self::assertNotFalse($qb->executeQuery()->fetchOne(), 'The restore is recorded in the event log');
	}

	/**
	 * A collection that stops right after moving an object to the remote
	 * trash, before recording it as trashed (a crash, a timeout), leaves it
	 * "being trashed". The next collection finds it in the trash of its day:
	 * a placeholder that turns up again brings it back, as for any trashed
	 * object.
	 */
	public function testTrashingInterruptedAfterTheMoveIsCompletedAndCanBeUndone(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$placeholder = $this->coldFile($uid, 'photo.jpg', $content);
		$backup = file_get_contents($this->physicalPath($this->file($uid, 'photo.jpg')));
		$this->deletePermanently($uid, 'photo.jpg');
		$this->sweepAndCollect();
		\OCA\NcTier\Service\FaultInjector::onNext('gc.trashed', static function (): void {
			throw new \RuntimeException('the collection stops here');
		});
		usleep(1_100_000);
		try {
			Server::get(\OCA\NcTier\Service\Maintenance::class)->sweepAndCollect(true, false);
			self::fail('The collection was meant to stop');
		} catch (\RuntimeException $e) {
			self::assertSame('the collection stops here', $e->getMessage());
		}
		self::assertSame(ObjectState::TRASHING, $this->object($placeholder)->state);
		self::assertFileDoesNotExist($this->objectPath($placeholder), 'Moved to the remote trash');

		// The placeholder comes back from a backup of the server.
		$userFiles = dirname($this->physicalPathOfFolder($uid)) . '/files';
		file_put_contents($userFiles . '/restored.jpg', $backup);
		$this->scanFiles($uid);

		[$sweep, $gc] = $this->sweepAndCollect();
		self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
		self::assertSame(1, $gc->restored);
		self::assertSame(ObjectState::PRESENT, $this->object($placeholder)->state);
		self::assertFileExists($this->objectPath($placeholder));
		self::assertSame($content, $this->file($uid, 'restored.jpg')->getContent());
	}

	/**
	 * Stopped before the move, the object is still where it was: the audit
	 * knows it, and the next collection takes it as present again.
	 */
	public function testTrashingInterruptedBeforeTheMoveIsUndone(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$placeholder = $this->coldFile($uid, 'a.jpg', $content);
		$object = $this->object($placeholder);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('nctier_objects')
			->set('state', $qb->createNamedParameter(ObjectState::TRASHING))
			->set('trash_day', $qb->createNamedParameter(gmdate('Y-m-d')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($object->id)))
			->executeStatement();

		$audit = Server::get(AuditService::class)->audit();
		self::assertSame(0, $audit->unknownObjects, 'An object being trashed is no unknown object');

		$this->sweepAndCollect();
		self::assertSame(ObjectState::PRESENT, $this->object($placeholder)->state);
		self::assertNull($this->object($placeholder)->trashDay);
		self::assertFileExists($this->objectPath($placeholder));
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	/**
	 * Content changed on the NAS that keeps the size: the audit hashes the
	 * objects where the store can do so without sending them, the longest
	 * unchecked first, and treats a changed one like a missing one.
	 */
	public function testAuditFindsOtherContentOfTheSameSize(): void {
		$uid = $this->createUser();
		$changed = $this->coldFile($uid, 'changed.jpg');
		$intact = $this->coldFile($uid, 'intact.jpg');
		$path = $this->objectPath($changed);
		$bytes = (string)file_get_contents($path);
		$bytes[1000] = chr(ord($bytes[1000]) ^ 0xff);
		file_put_contents($path, $bytes);
		$checkedBefore = $this->object($intact)->verifiedAt;
		sleep(1);

		$report = Server::get(AuditService::class)->audit();

		self::assertCount(1, $report->problems, implode("\n", $report->problems));
		self::assertStringContainsString($changed->objectKey, $report->problems[0]);
		self::assertSame(ObjectState::MISSING, $this->object($changed)->state);
		self::assertSame(ObjectState::PRESENT, $this->object($intact)->state);
		self::assertGreaterThan($checkedBefore, $this->object($intact)->verifiedAt, 'The intact one was checked too');
		self::assertArrayHasKey('objects-missing', Server::get(\OCA\NcTier\Service\HealthService::class)->problems(false));
	}

	/**
	 * An object the store cannot read just now (no read permission, a mount
	 * with an I/O error) is no proof of damage: neither the audit nor the
	 * check before an eviction takes it for damaged, and both try again.
	 */
	public function testAnObjectTheStoreCannotReadIsNotTakenForDamaged(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(150_000));
		$this->age($file);
		$this->uploadOnly();
		$object = $this->objectOfFile($file->getId());
		$path = $this->objectPathOfKey($object->objectKey);
		$mode = fileperms($path) & 0777;
		self::assertTrue(chmod($path, 0));
		try {
			$report = Server::get(AuditService::class)->audit();
			self::assertSame([], $report->problems, implode("\n", $report->problems));
			self::assertSame(1, $report->contentUnchecked);

			$evictions = $this->evictOnly();
			self::assertCount(1, $evictions->errors, 'Not evicted, and said why');
			self::assertSame(ObjectState::PRESENT, Server::get(ObjectRepository::class)->find($object->id)?->state);
			self::assertSame(\OCA\NcTier\Db\FileState::CACHED, Server::get(\OCA\NcTier\Db\FileIndex::class)->get($file->getId())?->state, 'The file stays local');
		} finally {
			chmod($path, $mode);
		}

		self::assertSame(1, Server::get(AuditService::class)->audit()->contentChecked);
		$this->evictOnly();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	/**
	 * Each audit hashes only so much. The objects never checked, then those
	 * checked longest ago, come first, so that every object is checked in turn.
	 */
	public function testContentChecksTakeTheLongestUncheckedFirst(): void {
		$uid = $this->createUser();
		$recent = $this->object($this->coldFile($uid, 'recent.jpg'));
		$old = $this->object($this->coldFile($uid, 'old.jpg'));
		$never = $this->object($this->coldFile($uid, 'never.jpg'));
		foreach ([$recent->id => time() - 60, $old->id => time() - 30 * 86400, $never->id => null] as $id => $verifiedAt) {
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->update('nctier_objects')
				->set('verified_at', $qb->createNamedParameter($verifiedAt, $verifiedAt === null ? \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_NULL : \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}

		$next = Server::get(ObjectRepository::class)->findLeastRecentlyVerified($recent->storeId, 2);

		self::assertSame([$never->id, $old->id], array_map(static fn (\OCA\NcTier\Db\ObjectRow $row): int => $row->id, $next));
	}

	/**
	 * Nothing stops tiering while an audit lists the store. An object
	 * uploaded after the listing is in the database but not in the listing,
	 * and is no loss.
	 */
	public function testAnUploadWhileTheStoreIsListedIsNoLoss(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'before.jpg');
		$this->age($this->writeFile($uid, 'during.jpg', self::randomContent(150_000)));
		FaultInjector::onNext('audit.listed', function (): void {
			$this->tier();
		});

		$report = Server::get(AuditService::class)->audit();

		self::assertSame([], $report->problems, implode("\n", $report->problems));
		self::assertSame(ObjectState::PRESENT, $this->object($this->assertPlaceholder($this->file($uid, 'during.jpg')))->state);
	}

	/**
	 * Garbage collection may take an object to the NAS trash while an audit
	 * checks its content (occ nctier:sweep --gc meanwhile): no loss either.
	 */
	public function testAnObjectCollectedWhileItsContentIsCheckedIsNoLoss(): void {
		$uid = $this->createUser();
		$collected = $this->coldFile($uid, 'collected.jpg');
		$this->coldFile($uid, 'kept.jpg');
		FaultInjector::onNext('audit.content', function () use ($collected): void {
			// What a collection does: mark it, then move it away.
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->update('nctier_objects')
				->set('state', $qb->createNamedParameter(ObjectState::TRASHING, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('object_key', $qb->createNamedParameter($collected->objectKey)))
				->executeStatement();
			unlink($this->objectPath($collected));
		});

		$report = Server::get(AuditService::class)->audit();

		self::assertSame([], $report->problems, implode("\n", $report->problems));
		self::assertSame(ObjectState::TRASHING, $this->object($collected)->state);
		self::assertSame(1, $report->contentChecked);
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
			$this->removeFromTrash($item);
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

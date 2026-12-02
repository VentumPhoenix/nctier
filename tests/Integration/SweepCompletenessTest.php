<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Db\RunRepository;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Service\FaultInjector;
use OCA\NcTier\Service\FileResolver;
use OCA\NcTier\Service\GarbageCollector;
use OCA\NcTier\Service\JobLock;
use OCA\NcTier\Service\PlaceholderProvider;
use OCA\NcTier\Service\Settings;
use OCA\NcTier\Service\SweepService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * A sweep may only count as complete if it really looked everywhere a
 * placeholder can be (design §9.2). A complete sweep that missed one would
 * let garbage collection delete data that is still in use.
 */
final class SweepCompletenessTest extends IntegrationTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->settings->set('gc_retention_days', '0');
		$this->settings->set('remote_trash_days', '1');
	}

	/**
	 * Nextcloud keeps its own data in "appdata_<instance id>", which the sweep
	 * skips. A user may be called "appdata_something" too.
	 */
	public function testHomeOfAUserNamedLikeAppDataIsSwept(): void {
		$uid = $this->createUser('appdata_');
		$content = self::randomContent(200_000);
		$original = $this->coldFile($uid, 'a.jpg', $content);
		// The copy has no index row: only its placeholder refers to the object.
		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/copy.jpg');
		// (Nextcloud keeps no trash bin for such a user; the file is just gone.)
		$this->loginAsUser($uid);
		$this->file($uid, 'a.jpg')->delete();
		$this->logout();
		self::assertFalse($this->userFolder($uid)->nodeExists('a.jpg'));

		for ($i = 0; $i < 3; $i++) {
			[$sweep, $gc] = $this->sweepAndCollect();
			self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
			self::assertSame(0, $gc->trashed, 'The copy still needs the object');
		}
		self::assertFileExists($this->objectPath($original));
		self::assertSame($content, $this->file($uid, 'copy.jpg')->getContent());
	}

	/**
	 * User backends such as LDAP can give users a home outside the data
	 * directory; the sweep asks every user for their home.
	 */
	public function testHomeOutsideTheDataDirectoryIsSwept(): void {
		$uid = $this->createUser();
		$original = $this->coldFile($uid, 'a.jpg');
		$bytes = (string)file_get_contents($this->physicalPath($this->file($uid, 'a.jpg')));
		$this->deletePermanently($uid, 'a.jpg');
		$home = '/srv/nas/home-' . bin2hex(random_bytes(4));
		mkdir($home . '/files', 0770, true);
		file_put_contents($home . '/files/a.jpg', $bytes);
		try {
			$sweeps = $this->sweepWithExtraUserHome($home);
			for ($i = 0; $i < 3; $i++) {
				usleep(1_100_000);
				$sweep = $sweeps->sweep();
				self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
				self::assertSame(0, Server::get(GarbageCollector::class)->collect($sweep)->trashed, 'The placeholder in the outside home still needs the object');
			}
			self::assertContains($home . '/files/a.jpg', $sweep->placeholderSample);
			self::assertFileExists($this->objectPath($original));
		} finally {
			self::removeTree($home);
		}
	}

	/**
	 * Should the walk ever miss a location (a bug in finding the roots), the
	 * index catches it: a cold row whose placeholder is still there, but whose
	 * object the walk did not see, makes the sweep incomplete.
	 */
	public function testPlaceholderTheWalkMissedMakesTheSweepIncomplete(): void {
		$uid = $this->createUser();
		$missed = $this->coldFile($uid, 'a.jpg');
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		$object = Server::get(ObjectRepository::class)->findByKey($missed->storeId, $missed->objectKey);
		self::assertNotNull($object);

		FaultInjector::onNext('sweep.before_cross_check', static function () use ($object): void {
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->update('nctier_objects')
				->set('last_seen_sweep', $qb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($object->id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->executeStatement();
		});
		[$sweep, $gc] = $this->sweepAndCollect();

		self::assertFalse($sweep->isComplete());
		self::assertStringContainsString('missed the placeholder', (string)$sweep->errorSummary());
		self::assertNotNull($gc->notRun);
		self::assertFileExists($this->objectPath($gone));
		self::assertFileExists($this->objectPath($missed));
	}

	/**
	 * With `localstorage.allowsymlinks`, Nextcloud serves files behind
	 * symlinks, so the sweep must look there too, without looping for ever.
	 */
	public function testSweepFollowsSymlinksWhenNextcloudDoesAndSurvivesLoops(): void {
		$uid = $this->createUser();
		$original = $this->coldFile($uid, 'a.jpg');
		$bytes = (string)file_get_contents($this->physicalPath($this->file($uid, 'a.jpg')));
		$this->deletePermanently($uid, 'a.jpg');
		$filesDir = dirname($this->physicalPath($this->writeFile($uid, 'x.txt', 'x')));
		$outside = '/srv/nas/linked-' . bin2hex(random_bytes(4));
		mkdir($outside, 0770, true);
		file_put_contents($outside . '/a.jpg', $bytes);
		symlink($outside, $outside . '/loop');
		symlink($outside, $filesDir . '/Linked');
		// A link whose target is gone is passed by, as Nextcloud passes it.
		symlink($outside . '/gone', $filesDir . '/Dangling');
		try {
			$sweeps = $this->sweepFollowingSymlinks();
			for ($i = 0; $i < 3; $i++) {
				usleep(1_100_000);
				$sweep = $sweeps->sweep();
				self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
				self::assertSame(0, Server::get(GarbageCollector::class)->collect($sweep)->trashed, 'The placeholder behind the symlink still needs the object');
			}
			self::assertContains($outside . '/a.jpg', $sweep->placeholderSample);
			self::assertFileExists($this->objectPath($original));
		} finally {
			unlink($filesDir . '/Linked');
			unlink($filesDir . '/Dangling');
			unlink($outside . '/loop');
			self::removeTree($outside);
		}
	}

	/**
	 * A storage whose directory the sweep cannot work out (a hashed id that
	 * belongs to no user) might hold placeholders: nothing may be deleted.
	 */
	public function testStorageOfUnknownLocationMakesTheSweepIncomplete(): void {
		$uid = $this->createUser();
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		$db = Server::get(IDBConnection::class);
		$hashed = md5('home::ghost-' . bin2hex(random_bytes(4)));
		$insert = $db->getQueryBuilder();
		$insert->insert('storages')->values(['id' => $insert->createNamedParameter($hashed), 'available' => $insert->createNamedParameter(1)])->executeStatement();
		try {
			for ($i = 0; $i < 3; $i++) {
				[$sweep, $gc] = $this->sweepAndCollect();
				self::assertFalse($sweep->isComplete());
				self::assertStringContainsString('Cannot determine the location of storage ' . $hashed, (string)$sweep->errorSummary());
				self::assertNotNull($gc->notRun);
			}
		} finally {
			$qb = $db->getQueryBuilder();
			$qb->delete('storages')->where($qb->expr()->eq('id', $qb->createNamedParameter($hashed)))->executeStatement();
		}
		self::assertFileExists($this->objectPath($gone));
	}

	/**
	 * The top level of the data directory holds Nextcloud's own files, the
	 * SQLite database among them. The sweep must not open them: closing the
	 * database file would drop this process's SQLite locks.
	 */
	public function testFilesAtTheTopOfTheDataDirectoryAreNeverOpened(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg');
		$dataDir = rtrim(Server::get(IConfig::class)->getSystemValueString('datadirectory'), '/');
		$top = $dataDir . '/nctier-test-' . bin2hex(random_bytes(4)) . '.db';
		file_put_contents($top, (string)file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
		try {
			[$sweep] = $this->sweepAndCollect();
			self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
			self::assertNotContains($top, $sweep->placeholderSample, 'Not even read');
		} finally {
			unlink($top);
		}
	}

	/**
	 * Photo libraries hold many thousands of files. The sweep writes what it
	 * finds in batches, so its memory must not grow with their number.
	 */
	public function testSweepOverThousandsOfPlaceholdersStaysSmall(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg');
		$physical = $this->physicalPath($this->file($uid, 'a.jpg'));
		$header = (string)file_get_contents($physical, false, null, 0, 4096);
		$size = (int)filesize($physical);
		$many = dirname($physical) . '/many';
		for ($dir = 0; $dir < 10; $dir++) {
			mkdir($many . '/' . $dir, 0770, true);
		}
		try {
			for ($i = 0; $i < 5000; $i++) {
				// Sparse copies: the header, then a hole up to the full size.
				$handle = fopen(sprintf('%s/%d/%04d.jpg', $many, intdiv($i, 500), $i), 'xb');
				self::assertIsResource($handle);
				fwrite($handle, $header);
				ftruncate($handle, $size);
				fclose($handle);
			}
			usleep(1_100_000);
			memory_reset_peak_usage();
			$before = memory_get_usage();
			$started = microtime(true);

			$sweep = Server::get(SweepService::class)->sweep();

			$seconds = microtime(true) - $started;
			self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
			self::assertGreaterThanOrEqual(5001, $sweep->placeholders);
			self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before, 'Memory must not grow with the number of placeholders');
			self::assertLessThan(120, $seconds, sprintf('5000 placeholders took %.1f s', $seconds));
		} finally {
			self::removeTree($many);
		}
	}

	public function testUnreadableDirectoryMakesTheSweepIncomplete(): void {
		$uid = $this->createUser();
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		$this->writeFile($uid, 'Locked/readme.txt', 'x');
		$locked = dirname($this->physicalPath($this->file($uid, 'Locked/readme.txt')));

		chmod($locked, 0);
		try {
			for ($i = 0; $i < 3; $i++) {
				[$sweep, $gc] = $this->sweepAndCollect();
				self::assertFalse($sweep->isComplete());
				self::assertStringContainsString('Cannot read directory', (string)$sweep->errorSummary());
				self::assertNotNull($gc->notRun, 'Nothing may be deleted after an incomplete sweep');
			}
		} finally {
			chmod($locked, 0770);
		}
		self::assertFileExists($this->objectPath($gone));
	}

	/**
	 * An index row whose file exists where nctier cannot read it (a storage
	 * that is not of type Local, an SFTP external storage say) cannot be
	 * checked, so it keeps its object.
	 */
	public function testIndexRowOfAFileNctierCannotReadKeepsItsObject(): void {
		$uid = $this->createUser();
		$gone = $this->coldFile($uid, 'gone.jpg');
		$index = Server::get(\OCA\NcTier\Db\FileIndex::class);
		$row = $index->get($this->file($uid, 'gone.jpg')->getId());
		self::assertNotNull($row);
		$this->deletePermanently($uid, 'gone.jpg');
		[$foreign, $storage] = $this->fileInAStorageNctierCannotRead();
		try {
			$index->put($foreign, $row->objectId, \OCA\NcTier\Db\FileState::COLD, $row->storageId, $row->localSize, $row->localMtime, 0, null, time());
			for ($i = 0; $i < 3; $i++) {
				[$sweep, $gc] = $this->sweepAndCollect();
				self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
				self::assertGreaterThanOrEqual(1, $sweep->unverifiedIndexRows);
				self::assertSame(0, $gc->trashed);
			}
			self::assertFileExists($this->objectPath($gone));
		} finally {
			$index->deleteIf($foreign, $row->objectId, \OCA\NcTier\Db\FileState::COLD);
			$this->removeStorage($storage);
		}
	}

	/**
	 * Outside home folders, a row whose file is in a storage of type Local
	 * (the data directory's own, here) is checked like any other: a file
	 * there that is no placeholder for the object makes the row stale.
	 */
	public function testIndexRowOfAFileInAnotherLocalStorageIsChecked(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'gone.jpg');
		$index = Server::get(\OCA\NcTier\Db\FileIndex::class);
		$row = $index->get($this->file($uid, 'gone.jpg')->getId());
		self::assertNotNull($row);
		$this->deletePermanently($uid, 'gone.jpg');
		$foreign = $this->fileIdOutsideHomes();
		$index->put($foreign, $row->objectId, \OCA\NcTier\Db\FileState::COLD, $row->storageId, $row->localSize, $row->localMtime, 0, null, time());

		[$sweep] = $this->sweepAndCollect();

		self::assertSame(0, $sweep->unverifiedIndexRows);
		self::assertGreaterThanOrEqual(1, $sweep->staleIndexRows);
		self::assertNull($index->get($foreign), 'The row is gone');
	}

	/**
	 * When a user is deleted, their files go and so do their index rows; their
	 * objects are collected like those of any deleted file.
	 */
	public function testObjectsOfADeletedUserAreCollected(): void {
		$uid = $this->createUser();
		$other = $this->createUser();
		$theirs = $this->coldFile($uid, 'a.jpg');
		$kept = $this->coldFile($other, 'b.jpg', $keptContent = self::randomContent(200_000));
		$this->logout();
		Server::get(\OCP\IUserManager::class)->get($uid)?->delete();

		$this->sweepAndCollect();
		[, $gc] = $this->sweepAndCollect();
		self::assertSame(1, $gc->trashed);
		self::assertSame(ObjectState::TRASHED, $this->objectState($theirs));
		self::assertSame(ObjectState::PRESENT, $this->objectState($kept));
		self::assertSame($keptContent, $this->file($other, 'b.jpg')->getContent());
	}

	public function testAuditTreatsAnObjectOfTheWrongSizeAsMissing(): void {
		$uid = $this->createUser();
		$placeholder = $this->coldFile($uid, 'a.jpg');
		$handle = fopen($this->objectPath($placeholder), 'r+b');
		ftruncate($handle, 1000);
		fclose($handle);

		$report = Server::get(\OCA\NcTier\Service\AuditService::class)->audit();
		self::assertStringContainsString('1000 bytes instead of', implode("\n", $report->problems));
		self::assertSame(ObjectState::MISSING, $this->objectState($placeholder));
		self::assertSame([$uid . '/files/a.jpg'], $report->affectedFiles[$placeholder->objectKey] ?? null);
	}

	public function testAuditReportsUnknownObjectsAndNeverDeletesThem(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg');
		$unknown = $this->objectPathOfKey(str_repeat('ab', 16));
		@mkdir(dirname($unknown), 0770, true);
		file_put_contents($unknown, 'not from this database');

		$report = Server::get(\OCA\NcTier\Service\AuditService::class)->audit();
		self::assertSame([], $report->problems);
		self::assertSame(1, $report->unknownObjects);
		self::assertSame([str_repeat('ab', 16)], $report->unknownSample);
		for ($i = 0; $i < 2; $i++) {
			$this->sweepAndCollect();
		}
		self::assertFileExists($unknown, 'Objects the database does not know are never deleted');
	}

	/**
	 * The sweep as it runs, but with one more user whose home is $home.
	 */
	private function sweepWithExtraUserHome(string $home): SweepService {
		$real = Server::get(IUserManager::class);
		$extra = $this->createMock(IUser::class);
		$extra->method('getUID')->willReturn('ldap-user-' . bin2hex(random_bytes(3)));
		$extra->method('getHome')->willReturn($home);
		$users = $this->createMock(IUserManager::class);
		$users->method('callForAllUsers')->willReturnCallback(static function (\Closure $callback, ...$rest) use ($real, $extra): void {
			$real->callForAllUsers($callback, ...$rest);
			$callback($extra);
		});
		return $this->sweepService($users, Server::get(IConfig::class));
	}

	/**
	 * The sweep as it runs with `localstorage.allowsymlinks` switched on.
	 */
	private function sweepFollowingSymlinks(): SweepService {
		$real = Server::get(IConfig::class);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(static fn (string $key, string $default = '') => $real->getSystemValueString($key, $default));
		$config->method('getSystemValueBool')->willReturnCallback(static fn (string $key, bool $default = false) => $key === 'localstorage.allowsymlinks' ? true : $real->getSystemValueBool($key, $default));
		$config->method('getSystemValue')->willReturnCallback(static fn (string $key, mixed $default = '') => $real->getSystemValue($key, $default));
		return $this->sweepService(Server::get(IUserManager::class), $config);
	}

	private function sweepService(IUserManager $users, IConfig $config): SweepService {
		return new SweepService(
			Server::get(Settings::class), Server::get(PlaceholderProvider::class), Server::get(ObjectRepository::class),
			Server::get(FileIndex::class), Server::get(FileResolver::class), Server::get(RunRepository::class),
			Server::get(JobLock::class), Server::get(FaultInjector::class), $config, Server::get(IDBConnection::class), $users,
			Server::get(ITimeFactory::class), Server::get(LoggerInterface::class),
		);
	}

	private function objectState(Placeholder $placeholder): int {
		$row = Server::get(ObjectRepository::class)->findByKey($placeholder->storeId, $placeholder->objectKey);
		self::assertNotNull($row);
		return $row->state;
	}

	/**
	 * A file id of the root storage (outside every home folder).
	 */
	/**
	 * A file in a storage of a type nctier does not wrap, as Nextcloud's
	 * cache knows it.
	 *
	 * @return array{0: int, 1: int} its file id and its storage's numeric id
	 */
	private function fileInAStorageNctierCannotRead(): array {
		$db = Server::get(\OCP\IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->insert('storages')->values(['id' => $qb->createNamedParameter('sftp::nctier-test-' . bin2hex(random_bytes(4)) . '/')])->executeStatement();
		$storage = $qb->getLastInsertId();
		$qb = $db->getQueryBuilder();
		$qb->insert('filecache')->values([
			'storage' => $qb->createNamedParameter($storage, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
			'path' => $qb->createNamedParameter('a.jpg'),
			'path_hash' => $qb->createNamedParameter(md5('a.jpg')),
			'name' => $qb->createNamedParameter('a.jpg'),
		])->executeStatement();
		return [$qb->getLastInsertId(), $storage];
	}

	private function removeStorage(int $storage): void {
		$db = Server::get(\OCP\IDBConnection::class);
		foreach (['filecache' => 'storage', 'storages' => 'numeric_id'] as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($storage, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))->executeStatement();
		}
	}

	private function fileIdOutsideHomes(): int {
		$qb = Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->select('f.fileid')->from('filecache', 'f')
			->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
			->where($qb->expr()->like('s.id', $qb->createNamedParameter('local::%')))
			->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('appdata_%/%')))
			->setMaxResults(1);
		$fileId = $qb->executeQuery()->fetchOne();
		self::assertNotFalse($fileId, 'Expected some file of the root storage');
		return (int)$fileId;
	}
}

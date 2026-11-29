<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\BackgroundJob\TierJob;
use OCA\NcTier\Db\AccessRepository;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Service\Outcome;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\TieringRunner;
use OCA\NcTier\Store\StoreConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IPreview;
use OCP\IUserManager;
use OCP\Server;

/**
 * Which files move when (design §8): the settings an administrator chooses.
 * Unlike most other tests, these runs are not forced, so mode and time
 * window apply as they do for the background job.
 */
final class PolicyTest extends IntegrationTestCase {
	/** @var list<string> */
	private array $groups = [];

	protected function tearDown(): void {
		foreach ($this->groups as $gid) {
			Server::get(IGroupManager::class)->get($gid)?->delete();
		}
		foreach (['exclude_users', 'exclude_groups', 'include_groups', 'exclude_paths', 'max_mib_per_run'] as $key) {
			$this->settings->set($key, '');
		}
		parent::tearDown();
	}

	/**
	 * By default the storage hogs move (design §8.2): pictures, raw photos,
	 * videos, archives and disk images, also those Nextcloud knows no MIME
	 * type for. Audio, documents and text stay unless chosen.
	 */
	public function testByDefaultTheStorageHogsMove(): void {
		$this->settings->set('mimetypes', '');
		$uid = $this->createUser();
		$files = [
			'photo.jpg' => true, 'raw.dng' => true, 'clip.mp4' => true, 'backup.zip' => true,
			'Backup.ISO' => true, 'old.tar.xz' => true, 'vm.qcow2' => true,
			'song.mp3' => false, 'report.pdf' => false, 'notes.txt' => false,
		];
		foreach (array_keys($files) as $name) {
			$this->age($this->writeFile($uid, $name, self::randomContent(100_000)));
		}

		$this->tier();

		foreach ($files as $name => $cold) {
			self::assertSame($cold, $this->placeholderOf($this->file($uid, $name)) !== null, $name . ($cold ? ' should be cold' : ' should stay hot'));
		}

		$this->settings->set('mimetypes', 'audio/*, *.txt');
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'song.mp3'));
		$this->assertPlaceholder($this->file($uid, 'notes.txt'));
		$this->assertNotPlaceholder($this->file($uid, 'report.pdf'));
	}

	public function testModeOffRunsNothingUnlessAnAdministratorForcesIt(): void {
		$this->settings->set('mode', 'off');
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		$runner = Server::get(TieringRunner::class);

		self::assertStringContainsString('switched off', (string)$runner->runUploads(new RunOptions())->notRun);
		self::assertStringContainsString('switched off', (string)$runner->runEvictions(new RunOptions())->notRun);
		$this->runJob(TierJob::class);
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()));

		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	public function testDryRunModeOnlyReports(): void {
		$this->settings->set('mode', 'dry-run');
		$uid = $this->createUser();
		$big = $this->writeFile($uid, 'big.jpg', self::randomContent(300_000));
		$small = $this->writeFile($uid, 'small.jpg', self::randomContent(200_000));
		$this->age($big);
		$this->age($small);
		$runner = Server::get(TieringRunner::class);

		$report = $runner->runUploads(new RunOptions());
		self::assertNull($report->notRun);
		self::assertSame(2, $report->candidates);
		self::assertSame(500_000, $report->candidateBytes);
		self::assertStringEndsWith('big.jpg', $report->sample[0]['path'], 'Largest first');
		self::assertStringContainsString('dry-run', (string)$runner->runEvictions(new RunOptions())->notRun);
		$this->runJob(TierJob::class);
		self::assertNull(Server::get(FileIndex::class)->get($big->getId()));
		self::assertNull(Server::get(FileIndex::class)->get($small->getId()));
	}

	public function testTieringOnlyRunsInsideTheTimeWindow(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		$runner = Server::get(TieringRunner::class);

		$this->window(2 * 3600, 3 * 3600);
		self::assertStringContainsString('time window', (string)$runner->runUploads(new RunOptions())->notRun);
		self::assertStringContainsString('time window', (string)$runner->runEvictions(new RunOptions())->notRun);
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()));

		$this->window(-3600, 3600);
		self::assertNull($runner->runUploads(new RunOptions())->notRun);
		self::assertNull($runner->runEvictions(new RunOptions())->notRun);
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	public function testUsersGroupsAndPathsCanBeExcluded(): void {
		[$alice, $bob, $carol] = [$this->createUser(), $this->createUser(), $this->createUser()];
		$skip = $this->createGroup([$carol]);
		$files = [
			'alice/a.jpg' => true,
			'alice/Private/p.jpg' => false,
			'alice/Photos/2019/keep-1.jpg' => false,
			'alice/Photos/2019/other.jpg' => true,
			'bob/b.jpg' => false,
			'carol/c.jpg' => false,
		];
		foreach (array_keys($files) as $path) {
			[$uid, $relative] = explode('/', $path, 2);
			$this->age($this->writeFile(${$uid}, $relative, self::randomContent(150_000)));
		}
		$this->settings->set('exclude_users', $bob);
		$this->settings->set('exclude_groups', $skip);
		$this->settings->set('exclude_paths', 'Private,Photos/*/keep-*.jpg');

		$this->tier();

		foreach ($files as $path => $cold) {
			[$uid, $relative] = explode('/', $path, 2);
			self::assertSame($cold, $this->placeholderOf($this->file(${$uid}, $relative)) !== null, $path . ($cold ? ' should be cold' : ' should stay hot'));
		}

		// Only members of the included groups, if any are given.
		$only = $this->createGroup([$carol]);
		$this->settings->set('exclude_users', '');
		$this->settings->set('exclude_groups', '');
		$this->settings->set('include_groups', $only);
		$this->tier();
		$this->assertPlaceholder($this->file($carol, 'c.jpg'));
		$this->assertNotPlaceholder($this->file($bob, 'b.jpg'));
	}

	public function testLimitsPerRun(): void {
		$uid = $this->createUser();
		$other = $this->createUser();
		for ($i = 1; $i <= 4; $i++) {
			$this->age($this->writeFile($uid, 'f' . $i . '.jpg', self::randomContent(200_000)));
		}
		$theirs = $this->writeFile($other, 'theirs.jpg', self::randomContent(200_000));
		$this->age($theirs);
		$runner = Server::get(TieringRunner::class);

		self::assertSame(1, $runner->runUploads(new RunOptions(false, true, $other))->counts[Outcome::DONE] ?? 0, '--user');
		self::assertNotNull(Server::get(FileIndex::class)->get($theirs->getId()));
		self::assertSame(2, $runner->runUploads(new RunOptions(false, true, $uid, 2))->counts[Outcome::DONE] ?? 0, '--max-files');
		self::assertSame(1, $runner->runUploads(new RunOptions(false, true, $uid, null, 300_000))->counts[Outcome::DONE] ?? 0, '--max-bytes');
		$this->settings->set('max_mib_per_run', '1');
		self::assertSame(1, $runner->runUploads(new RunOptions(false, true))->counts[Outcome::DONE] ?? 0, 'All four are uploaded now');
	}

	/**
	 * A file larger than the whole budget of a run is uploaded on its own,
	 * at the start of a run: it never blocks the files after it.
	 */
	public function testAFileLargerThanTheBudgetOfARunDoesNotBlockTheOthers(): void {
		$uid = $this->createUser();
		$big = $this->writeFile($uid, 'big.jpg', self::randomContent(1_300_000));
		$small = $this->writeFile($uid, 'small.jpg', self::randomContent(200_000));
		$this->age($big);
		$this->age($small);
		$this->settings->set('max_mib_per_run', '1');
		$runner = Server::get(TieringRunner::class);
		$index = Server::get(FileIndex::class);

		self::assertSame(1, $runner->runUploads(new RunOptions(false, true, $uid))->counts[Outcome::DONE] ?? 0, 'One file per run');
		self::assertNotNull($index->get($big->getId()), 'The big file, on its own');
		self::assertSame(1, $runner->runUploads(new RunOptions(false, true, $uid))->counts[Outcome::DONE] ?? 0);
		self::assertNotNull($index->get($small->getId()), 'Then the small one');
	}

	public function testMinimumSizeIsNeverBelow64KiB(): void {
		$this->settings->set('min_size_kib', '1');
		self::assertSame(65536, $this->settings->minSizeBytes());
		$uid = $this->createUser();
		$this->age($this->writeFile($uid, 'below.jpg', self::randomContent(60_000)));
		$this->age($this->writeFile($uid, 'above.jpg', self::randomContent(70_000)));

		$this->tier();

		$this->assertNotPlaceholder($this->file($uid, 'below.jpg'));
		$this->assertPlaceholder($this->file($uid, 'above.jpg'));
	}

	/**
	 * A file is cold only when it was neither read nor changed for the
	 * minimum age (design §8.2).
	 */
	public function testARecentReadOrARecentChangeKeepsAFileHot(): void {
		$uid = $this->createUser();
		$read = $this->writeFile($uid, 'read.jpg', self::randomContent(150_000));
		$changed = $this->writeFile($uid, 'changed.jpg', self::randomContent(150_000));
		$old = $this->writeFile($uid, 'old.jpg', self::randomContent(150_000));
		foreach ([$read, $changed, $old] as $file) {
			$this->age($file);
		}
		Server::get(AccessRepository::class)->record($read->getId(), time());
		$this->file($uid, 'changed.jpg')->touch(time());
		touch($this->physicalPath($changed));

		$this->tier();

		$this->assertNotPlaceholder($this->file($uid, 'read.jpg'));
		$this->assertNotPlaceholder($this->file($uid, 'changed.jpg'));
		$this->assertPlaceholder($this->file($uid, 'old.jpg'));
	}

	/**
	 * Background jobs, scanners and occ read files too; that must not keep
	 * them hot (design §8.1).
	 */
	public function testReadsOnTheCommandLineDoNotCountAsAccess(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(150_000));
		$this->age($file);
		$aged = Server::get(AccessRepository::class)->lastAccess($file->getId());

		$this->file($uid, 'a.jpg')->getContent();
		$handle = $this->file($uid, 'a.jpg')->fopen('r');
		fclose($handle);

		self::assertSame($aged, Server::get(AccessRepository::class)->lastAccess($file->getId()));
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	/**
	 * With the file system's access times enabled, a file read outside
	 * Nextcloud's knowledge stays hot too (design §8.1).
	 */
	/**
	 * Path patterns as the admin page explains them: a folder covers
	 * everything in it, and * and ? also match across folders.
	 */
	public function testPathPatternsAsTheAdminPageExplainsThem(): void {
		$this->settings->set('exclude_paths', 'Documents, *.tmp, Work/202?/*');
		$finder = Server::get(\OCA\NcTier\Service\CandidateFinder::class);

		$cases = [
			'Documents/a.jpg' => true,
			'Documents/Deep/Down/a.jpg' => true,
			'DocumentsOld/a.jpg' => false,
			'a.tmp' => true,
			'Photos/2026/a.tmp' => true,
			'Work/2025/a.jpg' => true,
			'Work/2025/Deep/a.jpg' => true,
			'Work/1999/a.jpg' => false,
			'Photos/a.jpg' => false,
		];
		foreach ($cases as $path => $excluded) {
			self::assertSame($excluded, $finder->isExcludedPath($path), $path);
		}
	}

	/**
	 * The daily housekeeping forgets the reads of deleted files, also when no
	 * store is set up, so the table does not grow for ever.
	 */
	public function testReadsOfDeletedFilesAreForgotten(): void {
		$uid = $this->createUser();
		$kept = $this->writeFile($uid, 'kept.jpg', 'x');
		$gone = $this->writeFile($uid, 'gone.jpg', 'x');
		$later = $this->writeFile($uid, 'later.jpg', 'x');
		$access = Server::get(AccessRepository::class);
		foreach ([$kept, $gone, $later] as $file) {
			$access->record($file->getId(), time());
		}
		$this->deletePermanently($uid, 'gone.jpg');

		$this->runJob(\OCA\NcTier\BackgroundJob\MaintenanceJob::class);

		self::assertNull($access->lastAccess($gone->getId()));
		self::assertNotNull($access->lastAccess($kept->getId()));

		$this->deletePermanently($uid, 'later.jpg');
		$storeId = $this->settings->storeId();
		$this->settings->setStoreId(null);
		try {
			$this->runJob(\OCA\NcTier\BackgroundJob\MaintenanceJob::class);
		} finally {
			$this->settings->setStoreId($storeId);
		}
		self::assertNull($access->lastAccess($later->getId()), 'Also without a store');
		self::assertNotNull($access->lastAccess($kept->getId()));
	}

	public function testFileSystemAccessTimeCountsWhenEnabled(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(150_000));
		$this->age($file);
		$physical = $this->physicalPath($file);
		touch($physical, (int)filemtime($physical), time());

		$this->settings->set('use_fs_atime', 'yes');
		$this->tier();
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));

		$this->settings->set('use_fs_atime', 'no');
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	public function testMoreCandidatesThanFitOnOnePage(): void {
		$uid = $this->createUser();
		for ($i = 0; $i < 205; $i++) {
			$this->age($this->writeFile($uid, sprintf('many/%03d.jpg', $i), self::randomContent(66_000)));
		}

		$report = Server::get(TieringRunner::class)->runUploads(new RunOptions(false, true));

		self::assertSame(205, $report->counts[Outcome::DONE] ?? 0, 'Every page is processed');
	}

	/**
	 * Files in excluded or kept-local folders are left out after the query.
	 * A whole page of them must not end the search: the files after them
	 * (smaller ones, as the largest come first) move all the same.
	 */
	public function testAPageOfFilesThatAreLeftOutDoesNotEndTheSearch(): void {
		$uid = $this->createUser();
		for ($i = 0; $i < 205; $i++) {
			$this->age($this->writeFile($uid, sprintf('Kept/%03d.jpg', $i), self::randomContent(70_000)));
		}
		$after = $this->writeFile($uid, 'Later/after.jpg', self::randomContent(66_000));
		$this->age($after);
		\OCP\Server::get(\OCA\NcTier\Service\FileStateService::class)->setPinned($this->userFolder($uid)->get('Kept'), $uid, true);

		$report = Server::get(TieringRunner::class)->runUploads(new RunOptions(false, true, $uid));

		self::assertSame(1, $report->counts[Outcome::DONE] ?? 0, 'Only the file after the folder kept local');
		self::assertNotNull(Server::get(FileIndex::class)->get($after->getId()));
	}

	/**
	 * With previews made while the file is local, the gallery keeps working
	 * when the NAS is off (design §8.3).
	 */
	public function testPreviewsMadeBeforeTieringAreShownWhileTheNasIsOffline(): void {
		$uid = $this->createUser();
		$this->settings->set('previews_before_tiering', 'yes');
		$with = $this->writeFile($uid, 'with.jpg', self::photo());
		$this->age($with);
		$this->tier();
		$this->settings->set('previews_before_tiering', 'no');
		$without = $this->writeFile($uid, 'without.jpg', self::photo());
		$this->age($without);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'with.jpg'));
		$this->assertPlaceholder($this->file($uid, 'without.jpg'));

		$online = $this->stores->config();
		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();
		try {
			$previews = Server::get(IPreview::class);
			foreach ([[256, 256, true], [1024, 1024, false]] as [$width, $height, $crop]) {
				$preview = $previews->getPreview($this->file($uid, 'with.jpg'), $width, $height, $crop);
				self::assertGreaterThan(0, $preview->getSize(), $width . ' px preview while the NAS is offline');
			}
			try {
				$previews->getPreview($this->file($uid, 'without.jpg'), 256, 256, true);
				self::fail('Without a preview made beforehand, the original would be needed');
			} catch (\Throwable) {
			}
		} finally {
			$this->stores->saveConfig($online);
			$this->stores->markUp();
		}
	}

	/**
	 * A daily window from $fromSeconds to $toSeconds relative to now.
	 */
	private function window(int $fromSeconds, int $toSeconds): void {
		$zone = new \DateTimeZone(Server::get(IConfig::class)->getSystemValueString('default_timezone', 'UTC') ?: 'UTC');
		$at = static fn (int $offset): string => (new \DateTimeImmutable('@' . (time() + $offset)))->setTimezone($zone)->format('H:i');
		$this->settings->set('window_start', $at($fromSeconds));
		$this->settings->set('window_end', $at($toSeconds));
	}

	/**
	 * @param list<string> $members
	 */
	private function createGroup(array $members): string {
		$gid = 'nctier-' . bin2hex(random_bytes(4));
		$group = Server::get(IGroupManager::class)->createGroup($gid);
		self::assertNotNull($group);
		foreach ($members as $uid) {
			$group->addUser(Server::get(IUserManager::class)->get($uid));
		}
		$this->groups[] = $gid;
		return $gid;
	}

	/**
	 * @param class-string<\OCP\BackgroundJob\IJob> $class
	 */
	private function runJob(string $class): void {
		$job = Server::get($class);
		$method = new \ReflectionMethod($job, 'run');
		$method->invoke($job, null);
	}
}

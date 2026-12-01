<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\Files_Versions\Versions\IVersionManager;
use OCA\NcTier\BackgroundJob\MaintenanceJob;
use OCA\NcTier\BackgroundJob\RecallJob;
use OCA\NcTier\Db\PinRepository;
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Service\FaultInjector;
use OCA\NcTier\Service\FileStateService;
use OCP\Constants;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * Users see whether a file is cold, and keep files and folders local
 * (design §8.5).
 */
final class KeepLocalTest extends IntegrationTestCase {
	use HttpClient;

	protected function tearDown(): void {
		$this->settings->set('allow_user_pins', 'yes');
		parent::tearDown();
	}

	public function testAFileKeptLocalIsNeverMovedToColdStorage(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		Server::get(FileStateService::class)->setPinned($file, $uid, true);

		$this->tier();
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));

		Server::get(FileStateService::class)->setPinned($file, $uid, false);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	/**
	 * Kept local while an eviction run is already busy with the file, after
	 * it was chosen: it stays local all the same.
	 */
	public function testAFileKeptLocalDuringAnEvictionStaysLocal(): void {
		$uid = $this->createUser();
		$this->age($this->writeFile($uid, 'Album/a.jpg', self::randomContent(200_000)));
		$this->uploadOnly();
		Server::get(FaultInjector::class)->onNext('evict.temp_created', function () use ($uid): void {
			Server::get(FileStateService::class)->setPinned($this->userFolder($uid)->get('Album'), $uid, true);
		});

		$this->evictOnly();

		$this->assertNotPlaceholder($this->file($uid, 'Album/a.jpg'));
		$this->assertNoTempFiles(dirname($this->physicalPath($this->file($uid, 'Album/a.jpg'))));
	}

	public function testAFolderKeptLocalKeepsEverythingInsideLocal(): void {
		$uid = $this->createUser();
		$names = ['Keep/a.jpg' => false, 'Keep/deeper/b.jpg' => false, 'Keeper/c.jpg' => true, 'outside.jpg' => true];
		foreach (array_keys($names) as $path) {
			$this->age($this->writeFile($uid, $path, self::randomContent(150_000)));
		}
		Server::get(FileStateService::class)->setPinned($this->userFolder($uid)->get('Keep'), $uid, true);

		$this->tier();

		foreach ($names as $path => $cold) {
			self::assertSame($cold, $this->placeholderOf($this->file($uid, $path)) !== null, $path . ($cold ? ' should be cold' : ' should stay local'));
		}
	}

	/**
	 * Keeping a cold file local brings it back, whatever the cache budget,
	 * and it then stays local.
	 */
	public function testKeepingAColdFileLocalBringsItBackForGood(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg', $content = self::randomContent(200_000));
		$this->settings->set('cache_budget_mib', '0');

		Server::get(FileStateService::class)->setPinned($this->file($uid, 'a.jpg'), $uid, true);
		$this->runJob(RecallJob::class);

		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($content, file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
		$this->evictOnly();
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'), 'Over the budget, but kept local');
	}

	public function testKeepingAFolderLocalBringsBackTheColdFilesInIt(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'Album/a.jpg');
		$this->coldFile($uid, 'Album/2020/b.jpg');
		$this->coldFile($uid, 'other.jpg');

		Server::get(FileStateService::class)->setPinned($this->userFolder($uid)->get('Album'), $uid, true);
		$this->runJob(RecallJob::class);

		$this->assertNotPlaceholder($this->file($uid, 'Album/a.jpg'));
		$this->assertNotPlaceholder($this->file($uid, 'Album/2020/b.jpg'));
		$this->assertPlaceholder($this->file($uid, 'other.jpg'));
	}

	public function testTheSidebarApiShowsTheStateAndKeepsFilesLocal(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'cold.jpg');
		$hot = $this->writeFile($uid, 'hot.jpg', self::randomContent(200_000));
		$text = $this->writeFile($uid, 'notes.txt', self::randomContent(200_000));
		$cold = $this->file($uid, 'cold.jpg');

		$state = $this->appApi('GET', '/api/files/' . $cold->getId(), $uid);
		self::assertSame(200, $state['status'], $state['body']);
		self::assertSame('cold', $state['json']['state']);
		self::assertFalse($state['json']['pinned']);
		self::assertTrue($state['json']['canPin']);
		self::assertTrue($state['json']['eligible']);
		self::assertSame('hot', $this->appApi('GET', '/api/files/' . $hot->getId(), $uid)['json']['state']);
		$textState = $this->appApi('GET', '/api/files/' . $text->getId(), $uid)['json'];
		self::assertFalse($textState['eligible']);
		self::assertSame('type', $textState['notEligibleBecause'], 'The tab can say why a file stays');
		self::assertSame('folder', $this->appApi('GET', '/api/files/' . $this->userFolder($uid)->getId(), $uid)['json']['state']);

		$recall = $this->appApi('POST', '/api/files/' . $cold->getId() . '/recall', $uid);
		self::assertSame(200, $recall['status'], $recall['body']);
		self::assertTrue($recall['json']['recalling']);

		$pinned = $this->appApi('PUT', '/api/files/' . $hot->getId() . '/pin', $uid, ['pinned' => true]);
		self::assertSame(200, $pinned['status'], $pinned['body']);
		self::assertTrue($pinned['json']['pinned']);
		self::assertTrue(Server::get(PinRepository::class)->isPinned($hot->getId()));
		self::assertFalse($this->appApi('PUT', '/api/files/' . $hot->getId() . '/pin', $uid, ['pinned' => false])['json']['pinned']);
	}

	public function testOnlyUsersWhoMayChangeAFileKeepItLocal(): void {
		$owner = $this->createUser();
		$reader = $this->createUser();
		$stranger = $this->createUser();
		$file = $this->writeFile($owner, 'shared.jpg', self::randomContent(200_000));
		$this->loginAsUser($owner);
		$shares = Server::get(IShareManager::class);
		$share = $shares->newShare();
		$share->setNode($file)->setShareType(IShare::TYPE_USER)->setSharedWith($reader)->setSharedBy($owner)->setPermissions(Constants::PERMISSION_READ);
		$shares->createShare($share);
		$this->logout();
		$path = '/api/files/' . $file->getId();

		$asReader = $this->appApi('GET', $path, $reader);
		self::assertSame(200, $asReader['status'], 'A share recipient sees the state');
		self::assertFalse($asReader['json']['canPin']);
		$refused = $this->appApi('PUT', $path . '/pin', $reader, ['pinned' => true]);
		self::assertSame(403, $refused['status'], 'Read-only: may not keep it local');
		self::assertSame(['You cannot change this for this file.'], $refused['json']['errors'] ?? null, 'The sidebar shows why');
		$hidden = $this->appApi('GET', $path, $stranger);
		self::assertSame(404, $hidden['status'], 'Somebody else\'s file is not even visible');
		self::assertSame(['This file no longer exists, or you cannot see it any more.'], $hidden['json']['errors'] ?? null);
		self::assertSame(404, $this->appApi('PUT', $path . '/pin', $stranger, ['pinned' => true])['status']);
		self::assertFalse(Server::get(PinRepository::class)->isPinned($file->getId()));

		$this->settings->set('allow_user_pins', 'no');
		self::assertSame(403, $this->appApi('PUT', $path . '/pin', $owner, ['pinned' => true])['status'], 'The administrator switched it off');
		self::assertFalse($this->appApi('GET', $path, $owner)['json']['canPin']);
	}

	/**
	 * The Files app lists a folder with one PROPFIND and shows which files are
	 * cold and which are kept local.
	 */
	public function testFolderListingsCarryTheStateOfEveryFile(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'Album/cold.jpg');
		$this->coldFile($uid, 'Album/cached.jpg');
		$this->assertTrue(Server::get(\OCA\NcTier\Service\RecallService::class)->recallFile($this->file($uid, 'Album/cached.jpg')->getId(), false)->isDone());
		$this->writeFile($uid, 'Album/hot.jpg', self::randomContent(1000));
		$this->writeFile($uid, 'Album/pinned.jpg', self::randomContent(1000));
		$this->userFolder($uid)->newFolder('Album/Sub');
		Server::get(FileStateService::class)->setPinned($this->file($uid, 'Album/pinned.jpg'), $uid, true);

		$seen = $this->listedStates($uid, 'Album');
		self::assertSame(['folder', 'false'], $seen['Album']);
		self::assertSame(['cold', 'false'], $seen['cold.jpg']);
		self::assertSame(['cached', 'false'], $seen['cached.jpg']);
		self::assertSame(['hot', 'false'], $seen['hot.jpg']);
		self::assertSame(['hot', 'true'], $seen['pinned.jpg']);
		self::assertSame(['folder', 'false'], $seen['Sub'], 'Folders are always hot');
	}

	/**
	 * A copy of a cold file is cold too (the same object on the NAS), and the
	 * file list says so at once, not after the next sweep.
	 */
	public function testCopiesOfColdFilesAreColdInTheFileListAtOnce(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg', $a = self::randomContent(300_000));
		$this->coldFile($uid, 'Album/b.jpg', $b = self::randomContent(300_000));

		self::assertSame(201, $this->dav('COPY', $uid, 'a.jpg', null, ['Destination' => $this->davUrl($uid, 'copy.jpg')])['status']);
		self::assertSame(201, $this->dav('COPY', $uid, 'Album', null, ['Destination' => $this->davUrl($uid, 'Album2')])['status']);

		self::assertSame('cold', $this->listedStates($uid, '')['copy.jpg'][0]);
		self::assertSame('cold', $this->listedStates($uid, 'Album2')['b.jpg'][0]);
		$this->assertPlaceholder($this->file($uid, 'copy.jpg'));
		$this->assertPlaceholder($this->file($uid, 'Album2/b.jpg'));
		self::assertTrue($a === $this->dav('GET', $uid, 'copy.jpg')['body']);
		self::assertTrue($b === $this->dav('GET', $uid, 'Album2/b.jpg')['body']);
	}

	/**
	 * Overwriting a cold file makes it hot, and the file list says so at once;
	 * restoring its old, cold version makes it cold again.
	 */
	public function testAnOverwrittenColdFileIsHotInTheFileListAtOnce(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg', $old = self::randomContent(300_000));
		self::assertSame('cold', $this->listedStates($uid, '')['a.jpg'][0]);

		self::assertSame(204, $this->dav('PUT', $uid, 'a.jpg', self::randomContent(200_000))['status']);
		self::assertSame('hot', $this->listedStates($uid, '')['a.jpg'][0]);

		$this->restoreVersion($uid, 'a.jpg', $old);

		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame('cold', $this->listedStates($uid, '')['a.jpg'][0], 'The restored version is cold');
		self::assertTrue($old === $this->dav('GET', $uid, 'a.jpg')['body']);
	}

	/**
	 * Restoring a cold version of a file in a folder kept local brings it
	 * back, like a cold file that arrives there.
	 */
	public function testARestoredColdVersionInAFolderKeptLocalComesBack(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'Album/a.jpg', $old = self::randomContent(300_000));
		self::assertSame(204, $this->dav('PUT', $uid, 'Album/a.jpg', self::randomContent(200_000))['status']);
		Server::get(FileStateService::class)->setPinned($this->userFolder($uid)->get('Album'), $uid, true);
		$queue = Server::get(RecallQueue::class);
		self::assertFalse($queue->isQueued($this->file($uid, 'Album/a.jpg')->getId()), 'Hot when the folder is kept local');

		$this->restoreVersion($uid, 'Album/a.jpg', $old);

		self::assertTrue($queue->isQueued($this->file($uid, 'Album/a.jpg')->getId()), 'The restored cold version is brought back');
		$this->runJob(RecallJob::class);
		$this->assertNotPlaceholder($this->file($uid, 'Album/a.jpg'));
		self::assertTrue($old === $this->file($uid, 'Album/a.jpg')->getContent());
	}

	/**
	 * Roll a file back to its old version with this content, as the Files
	 * app does.
	 */
	private function restoreVersion(string $uid, string $path, string $content): void {
		$this->loginAsUser($uid);
		$user = Server::get(IUserManager::class)->get($uid);
		$versions = Server::get(IVersionManager::class);
		$file = $this->file($uid, $path);
		$found = null;
		foreach ($versions->getVersionsForFile($user, $file) as $version) {
			if ((int)$version->getRevisionId() === $file->getMTime()) {
				continue;
			}
			$handle = $versions->read($version);
			if (is_resource($handle) && stream_get_contents($handle) === $content) {
				$found = $version;
			}
		}
		self::assertNotNull($found, 'A version of ' . $path . ' with this content');
		$versions->rollback($found);
		$this->logout();
	}

	/**
	 * Pins are kept by file id: renaming a folder kept local, or moving a file
	 * kept local, keeps them local.
	 */
	public function testKeptLocalFollowsRenamesAndMoves(): void {
		$uid = $this->createUser();
		$this->age($this->writeFile($uid, 'Keep/a.jpg', self::randomContent(150_000)));
		$solo = $this->writeFile($uid, 'solo.jpg', self::randomContent(150_000));
		$this->age($solo);
		$this->userFolder($uid)->newFolder('Sub');
		$states = Server::get(FileStateService::class);
		$states->setPinned($this->userFolder($uid)->get('Keep'), $uid, true);
		$states->setPinned($solo, $uid, true);

		self::assertSame(201, $this->dav('MOVE', $uid, 'Keep', null, ['Destination' => $this->davUrl($uid, 'Kept')])['status']);
		self::assertSame(201, $this->dav('MOVE', $uid, 'solo.jpg', null, ['Destination' => $this->davUrl($uid, 'Sub/solo.jpg')])['status']);
		$this->tier();

		$this->assertNotPlaceholder($this->file($uid, 'Kept/a.jpg'));
		$this->assertNotPlaceholder($this->file($uid, 'Sub/solo.jpg'));
		self::assertSame('Kept', $states->describe($this->file($uid, 'Kept/a.jpg'))['pinnedVia']);
		self::assertTrue($states->describe($this->file($uid, 'Sub/solo.jpg'))['pinned']);
	}

	/**
	 * A cold file moved, copied or restored from the trash bin into a folder
	 * kept local comes back; the original of a copy stays cold.
	 */
	public function testColdFilesThatArriveInAFolderKeptLocalComeBack(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg');
		$this->coldFile($uid, 'b.jpg');
		$this->coldFile($uid, 'Album/c.jpg');
		$this->coldFile($uid, 'Later/d.jpg');
		$this->userFolder($uid)->newFolder('Keep');
		$this->loginAsUser($uid);
		$this->file($uid, 'Later/d.jpg')->delete();
		$this->logout();
		$states = Server::get(FileStateService::class);
		$states->setPinned($this->userFolder($uid)->get('Keep'), $uid, true);
		$states->setPinned($this->userFolder($uid)->get('Later'), $uid, true);
		$queue = Server::get(RecallQueue::class);

		self::assertSame(201, $this->dav('MOVE', $uid, 'a.jpg', null, ['Destination' => $this->davUrl($uid, 'Keep/a.jpg')])['status']);
		self::assertSame(201, $this->dav('COPY', $uid, 'b.jpg', null, ['Destination' => $this->davUrl($uid, 'Keep/b.jpg')])['status']);
		self::assertSame(201, $this->dav('MOVE', $uid, 'Album', null, ['Destination' => $this->davUrl($uid, 'Keep/Album')])['status']);
		$this->loginAsUser($uid);
		$user = Server::get(IUserManager::class)->get($uid);
		$trash = Server::get(ITrashManager::class);
		$items = array_values(array_filter($trash->listTrashRoot($user), static fn ($item): bool => $item->getName() === 'd.jpg'));
		self::assertCount(1, $items);
		$trash->restoreItem($items[0]);
		$this->logout();

		foreach (['Keep/a.jpg', 'Keep/b.jpg', 'Keep/Album/c.jpg', 'Later/d.jpg'] as $path) {
			self::assertTrue($queue->isQueued($this->file($uid, $path)->getId()), $path . ' is brought back');
		}
		self::assertFalse($queue->isQueued($this->file($uid, 'b.jpg')->getId()), 'The original of the copy stays cold');

		$this->runJob(RecallJob::class);
		foreach (['Keep/a.jpg', 'Keep/b.jpg', 'Keep/Album/c.jpg', 'Later/d.jpg'] as $path) {
			$this->assertNotPlaceholder($this->file($uid, $path), $path);
		}
		$this->assertPlaceholder($this->file($uid, 'b.jpg'));
	}

	/**
	 * Daily housekeeping brings back what is kept local but cold all the same,
	 * however it got there.
	 */
	public function testKeptLocalFilesThatAreStillColdComeBackDaily(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg');
		$this->coldFile($uid, 'Folder/b.jpg');
		$pins = Server::get(PinRepository::class);
		// Pinned behind the app's back: nothing is queued.
		$pins->pin($this->file($uid, 'a.jpg')->getId(), $uid, time());
		$pins->pin($this->userFolder($uid)->get('Folder')->getId(), $uid, time());
		$queue = Server::get(RecallQueue::class);
		self::assertFalse($queue->isQueued($this->file($uid, 'a.jpg')->getId()));

		$this->runJob(MaintenanceJob::class);

		self::assertTrue($queue->isQueued($this->file($uid, 'a.jpg')->getId()));
		self::assertTrue($queue->isQueued($this->file($uid, 'Folder/b.jpg')->getId()));
	}

	public function testTheFilesAppLoadsTheColdStorageScript(): void {
		$uid = $this->createUser();
		$page = $this->request('GET', self::$base . '/index.php/apps/files/', $uid);
		self::assertSame(200, $page['status']);
		self::assertStringContainsString('nctier/js/nctier-files', $page['body']);
	}

	public function testPinsOfDeletedFilesAreForgotten(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(1000));
		Server::get(FileStateService::class)->setPinned($file, $uid, true);
		$this->deletePermanently($uid, 'a.jpg');

		$this->runJob(MaintenanceJob::class);

		self::assertFalse(Server::get(PinRepository::class)->isPinned($file->getId()));
		self::assertSame(0, Server::get(RecallQueue::class)->attempts($file->getId()));
	}
}

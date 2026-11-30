<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Command\Recall;
use OCA\NcTier\Storage\TieringWrapper;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Group folders are not a tiering source in 0.1, but cold files that users
 * move or copy into one must keep working (design §1, §6.1, §13).
 */
final class GroupFolderTest extends IntegrationTestCase {
	private string $group;
	private string $mountPoint;
	private ?string $folderId = null;

	protected function setUp(): void {
		$apps = Server::get(IAppManager::class);
		// isInstalled() means "enabled" and is deprecated after Nextcloud 31.
		$enabled = method_exists($apps, 'isEnabledForAnyone') ? $apps->isEnabledForAnyone('groupfolders') : $apps->isInstalled('groupfolders');
		if (!$enabled) {
			if (getenv('NCTIER_OPTIONAL_GROUPFOLDERS') === '1') {
				self::markTestSkipped('Group folders are not available for this Nextcloud release');
			}
			self::fail('The groupfolders app is not enabled (dev/setup.sh installs it)');
		}
		parent::setUp();
		\OC_App::loadApp('groupfolders');
		$this->settings->set('gc_retention_days', '0');
		$this->settings->set('remote_trash_days', '1');
		$this->group = 'team-' . bin2hex(random_bytes(4));
		Server::get(IGroupManager::class)->createGroup($this->group);
		$this->mountPoint = 'Team ' . bin2hex(random_bytes(3));
		$this->folderId = trim($this->occ('groupfolders:create', $this->mountPoint));
		self::assertMatchesRegularExpression('/^\d+$/', $this->folderId);
		$this->occ('groupfolders:group', $this->folderId, $this->group, 'write', 'share', 'delete');
	}

	protected function tearDown(): void {
		if ($this->folderId !== null) {
			$this->occ('groupfolders:delete', '--force', $this->folderId);
		}
		Server::get(IGroupManager::class)->get($this->group)?->delete();
		parent::tearDown();
	}

	public function testColdFileMovedIntoAGroupFolderIsServedAndKeepsItsObject(): void {
		$uid = $this->member();
		$original = $this->coldFile($uid, 'a.jpg', $content = self::randomContent(300_000));
		$this->loginAsUser($uid);

		$this->file($uid, 'a.jpg')->move($this->userFolder($uid)->getPath() . '/' . $this->mountPoint . '/a.jpg');

		$moved = $this->file($uid, $this->mountPoint . '/a.jpg');
		self::assertTrue($this->placeholderInGroupFolder($moved)->sameObjectAs($original), 'Moved as a placeholder');
		self::assertSame($content, $moved->getContent());
		// Across storages a move is a copy and a delete, with a new file id:
		// the file list shows it as cold at once.
		$row = Server::get(\OCA\NcTier\Db\FileIndex::class)->get($moved->getId());
		self::assertNotNull($row, 'Indexed at once');
		self::assertSame(\OCA\NcTier\Db\FileState::COLD, $row->state);
		for ($i = 0; $i < 3; $i++) {
			[$sweep, $gc] = $this->sweepAndCollect();
			self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
			self::assertSame(0, $gc->trashed, 'The placeholder in the group folder still needs the object');
		}
		self::assertSame($content, $this->file($uid, $this->mountPoint . '/a.jpg')->getContent());

		// recall --all brings it back too, before the app is removed.
		$tester = new CommandTester(Server::get(Recall::class));
		self::assertSame(0, $tester->execute(['--all' => true]), $tester->getDisplay());
		self::assertStringContainsString('can now be disabled', $tester->getDisplay());
		$back = $this->file($uid, $this->mountPoint . '/a.jpg');
		$physical = $this->physicalPathInGroupFolder($back);
		self::assertNull(Server::get(\OCA\NcTier\Service\PlaceholderProvider::class)->files()->readFromPath($physical), 'Brought back in the group folder');
		self::assertTrue($content === file_get_contents($physical), 'Its content is back on disk');
		self::assertSame($content, $back->getContent());
	}

	/**
	 * In a group folder nctier sits above the folder's quota and ACL
	 * wrappers, so it lets them do the copy: Nextcloud copies the bytes of
	 * the placeholder. The copy is a valid placeholder, though not a sparse
	 * one (design §13).
	 */
	public function testColdFileCopiedIntoAGroupFolderStaysAPlaceholder(): void {
		$uid = $this->member();
		$original = $this->coldFile($uid, 'a.jpg', $content = self::randomContent(300_000));
		$this->loginAsUser($uid);

		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/' . $this->mountPoint . '/copy.jpg');

		$copy = $this->file($uid, $this->mountPoint . '/copy.jpg');
		self::assertTrue($this->placeholderInGroupFolder($copy)->sameObjectAs($original), 'Copied as a placeholder, not downloaded');
		self::assertSame($content, $copy->getContent());
		$row = Server::get(\OCA\NcTier\Db\FileIndex::class)->get($copy->getId());
		self::assertNotNull($row, 'Indexed as cold');
		self::assertSame(filemtime($this->physicalPathInGroupFolder($copy)), $row->localMtime, 'With the time it has on disk, as Nextcloud records it');

		$this->deletePermanently($uid, 'a.jpg');
		for ($i = 0; $i < 3; $i++) {
			[, $gc] = $this->sweepAndCollect();
			self::assertSame(0, $gc->trashed);
		}
		self::assertSame($content, $this->file($uid, $this->mountPoint . '/copy.jpg')->getContent());
	}

	/**
	 * A cold file in a group folder comes back when a member keeps it local,
	 * like one in a home folder. It then stays local: group folders are no
	 * tiering source.
	 */
	public function testAColdFileInAGroupFolderComesBackWhenKeptLocal(): void {
		$uid = $this->member();
		$this->coldFile($uid, 'a.jpg', $content = self::randomContent(300_000));
		$this->loginAsUser($uid);
		$this->file($uid, 'a.jpg')->move($this->userFolder($uid)->getPath() . '/' . $this->mountPoint . '/a.jpg');
		$this->logout();
		$moved = $this->file($uid, $this->mountPoint . '/a.jpg');
		$states = Server::get(\OCA\NcTier\Service\FileStateService::class);
		self::assertSame('cold', $states->describe($moved)['state']);

		$states->setPinned($moved, $uid, true);
		$queue = Server::get(\OCA\NcTier\Db\RecallQueue::class);
		self::assertTrue($queue->isQueued($moved->getId()), 'Asked to come back');
		$this->runJob(\OCA\NcTier\BackgroundJob\RecallJob::class);

		$back = $this->file($uid, $this->mountPoint . '/a.jpg');
		self::assertNull(Server::get(\OCA\NcTier\Service\PlaceholderProvider::class)->files()->readFromPath($this->physicalPathInGroupFolder($back)), 'Back in the group folder');
		self::assertSame($content, $back->getContent());
		self::assertFalse($queue->isQueued($moved->getId()));
		self::assertSame('cached', $states->describe($back)['state']);

		// Over the cache budget, files in home folders would go cold again.
		$this->settings->set('cache_budget_mib', '0');
		try {
			$this->evictOnly();
		} finally {
			$this->settings->set('cache_budget_mib', '20480');
		}
		self::assertNull(Server::get(\OCA\NcTier\Service\PlaceholderProvider::class)->files()->readFromPath($this->physicalPathInGroupFolder($back)), 'It stays local');
	}

	/**
	 * A copy in a group folder overwritten behind Nextcloud's back, with no
	 * other placeholder for its object: the sweep checks its index row and
	 * removes it, instead of keeping it for ever as unverifiable, so the
	 * file is hot and the object can be collected.
	 */
	public function testAColdCopyInAGroupFolderOverwrittenOutsideNextcloudIsHotAfterTheSweep(): void {
		$uid = $this->member();
		$this->coldFile($uid, 'a.jpg');
		$this->loginAsUser($uid);
		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/' . $this->mountPoint . '/copy.jpg');
		$copy = $this->file($uid, $this->mountPoint . '/copy.jpg');
		$this->deletePermanently($uid, 'a.jpg');
		$index = Server::get(\OCA\NcTier\Db\FileIndex::class);
		self::assertNotNull($index->get($copy->getId()), 'The copy is indexed as cold');

		file_put_contents($this->physicalPathInGroupFolder($copy), self::randomContent(300_000));
		[$sweep] = $this->sweepAndCollect();

		self::assertSame(0, $sweep->unverifiedIndexRows);
		self::assertNull($index->get($copy->getId()), 'Its row is gone');
	}

	private function member(): string {
		$uid = $this->createUser();
		Server::get(IGroupManager::class)->get($this->group)?->addUser(Server::get(IUserManager::class)->get($uid));
		return $uid;
	}

	private function placeholderInGroupFolder(File $file): \OCA\NcTier\Placeholder\Placeholder {
		$placeholder = Server::get(\OCA\NcTier\Service\PlaceholderProvider::class)->files()->readFromPath($this->physicalPathInGroupFolder($file));
		self::assertNotNull($placeholder, $file->getPath() . ' should be a placeholder');
		return $placeholder;
	}

	/**
	 * A group folder is a jail on the root storage: its paths are relative to
	 * the folder, the wrapper below it works with paths of the root storage.
	 */
	private function physicalPathInGroupFolder(File $file): string {
		$storage = $file->getStorage();
		$path = $file->getInternalPath();
		while ($storage instanceof \OC\Files\Storage\Wrapper\Wrapper) {
			if ($storage instanceof TieringWrapper) {
				return $storage->physicalPath($path);
			}
			if ($storage instanceof \OC\Files\Storage\Wrapper\Jail) {
				$path = $storage->getUnjailedPath($path);
			}
			$storage = $storage->getWrapperStorage();
		}
		self::fail('Group folders live on the wrapped root storage');
	}
}

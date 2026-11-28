<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\Files_Versions\Versions\IVersionManager;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Cold files must keep working with every Nextcloud feature that touches
 * files (design §6.3 and §13).
 */
final class NextcloudFeaturesTest extends IntegrationTestCase {
	public function testCopyIsCopyOnWrite(): void {
		$uid = $this->createUser();
		$content = self::randomContent(1_000_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$original = $this->assertPlaceholder($this->file($uid, 'a.jpg'));

		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/copy.jpg');

		$copy = $this->file($uid, 'copy.jpg');
		$copied = $this->assertPlaceholder($copy);
		self::assertTrue($copied->sameObjectAs($original), 'The copy must reference the same remote object');
		self::assertNotSame($file->getId(), $copy->getId());
		self::assertLessThan(256 * 1024, PlaceholderFile::allocatedBytes($this->physicalPath($copy)));
		self::assertSame($content, $copy->getContent());
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	public function testCopyOfFolderWithColdFiles(): void {
		$uid = $this->createUser();
		$a = $this->writeFile($uid, 'album/a.jpg', $contentA = self::randomContent(300_000));
		$b = $this->writeFile($uid, 'album/sub/b.jpg', $contentB = self::randomContent(400_000));
		$this->writeFile($uid, 'album/readme.txt', 'hello');
		$this->age($a);
		$this->age($b);
		$this->tier();

		$this->userFolder($uid)->get('album')->copy($this->userFolder($uid)->getPath() . '/album2');

		$this->assertPlaceholder($this->file($uid, 'album2/a.jpg'));
		$this->assertPlaceholder($this->file($uid, 'album2/sub/b.jpg'));
		self::assertSame($contentA, $this->file($uid, 'album2/a.jpg')->getContent());
		self::assertSame($contentB, $this->file($uid, 'album2/sub/b.jpg')->getContent());
		self::assertSame('hello', $this->file($uid, 'album2/readme.txt')->getContent());
	}

	/**
	 * A share recipient copies a shared cold file into their own files: a
	 * copy between two home storages (design §6.2, copyFromStorage).
	 */
	public function testShareRecipientCopiesAColdFile(): void {
		$owner = $this->createUser();
		$recipient = $this->createUser();
		$content = self::randomContent(600_000);
		$original = $this->coldFile($owner, 'shared.jpg', $content);
		$this->loginAsUser($owner);
		$shares = Server::get(\OCP\Share\IManager::class);
		$share = $shares->newShare();
		$share->setNode($this->file($owner, 'shared.jpg'))
			->setShareType(\OCP\Share\IShare::TYPE_USER)
			->setSharedWith($recipient)
			->setSharedBy($owner)
			->setPermissions(\OCP\Constants::PERMISSION_READ);
		$shares->createShare($share);

		$this->loginAsUser($recipient);
		// The share reaches the owner's wrapped storage; it is not wrapped a second time.
		$wrappers = 0;
		for ($storage = $this->file($recipient, 'shared.jpg')->getStorage(); $storage instanceof \OC\Files\Storage\Wrapper\Wrapper; $storage = $storage->getWrapperStorage()) {
			$wrappers += $storage instanceof \OCA\NcTier\Storage\TieringWrapper ? 1 : 0;
		}
		self::assertSame(1, $wrappers);
		$this->file($recipient, 'shared.jpg')->copy($this->userFolder($recipient)->getPath() . '/mine.jpg');

		$copy = $this->file($recipient, 'mine.jpg');
		self::assertSame($content, $copy->getContent());
		$copied = $this->placeholderOf($copy);
		self::assertNotNull($copied, 'The copy must be a placeholder, not a download of the whole file');
		self::assertTrue($copied->sameObjectAs($original));
		self::assertLessThan(256 * 1024, PlaceholderFile::allocatedBytes($this->physicalPath($copy)));
		$this->assertPlaceholder($this->file($owner, 'shared.jpg'));
	}

	/**
	 * `occ files:transfer-ownership` moves every file into another user's
	 * home: cold files move as placeholders and keep their objects.
	 */
	public function testTransferOwnershipMovesColdFilesAsTheyAre(): void {
		$this->settings->set('gc_retention_days', '0');
		$from = $this->createUser();
		$to = $this->createUser();
		$content = self::randomContent(300_000);
		$original = $this->coldFile($from, 'Photos/a.jpg', $content);
		$this->logout();

		$this->occ('files:transfer-ownership', $from, $to);

		$moved = null;
		foreach ($this->userFolder($to)->getDirectoryListing() as $node) {
			if (stripos($node->getName(), 'transferred from') === 0 && $node instanceof \OCP\Files\Folder && $node->nodeExists('Photos/a.jpg')) {
				$moved = $node->get('Photos/a.jpg');
			}
		}
		self::assertInstanceOf(\OCP\Files\File::class, $moved);
		self::assertTrue($this->assertPlaceholder($moved)->sameObjectAs($original), 'Moved as a placeholder, not downloaded');
		self::assertSame($content, $moved->getContent());
		for ($i = 0; $i < 2; $i++) {
			[, $gc] = $this->sweepAndCollect();
			self::assertSame(0, $gc->trashed);
		}
	}

	public function testMoveKeepsPlaceholderAndFileId(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$this->userFolder($uid)->newFolder('moved');

		$this->file($uid, 'a.jpg')->move($this->userFolder($uid)->getPath() . '/moved/b.jpg');

		$moved = $this->file($uid, 'moved/b.jpg');
		$this->assertPlaceholder($moved);
		self::assertSame($file->getId(), $moved->getId());
		self::assertSame($content, $moved->getContent());
	}

	public function testOverwriteKeepsOldContentAsVersionAndRollbackWorks(): void {
		$uid = $this->createUser();
		$this->loginAsUser($uid);
		$old = self::randomContent(600_000);
		$file = $this->writeFile($uid, 'a.jpg', $old);
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));

		$this->file($uid, 'a.jpg')->putContent('the new version');

		$user = Server::get(IUserManager::class)->get($uid);
		$manager = Server::get(IVersionManager::class);
		$file = $this->file($uid, 'a.jpg');
		$versions = $manager->getVersionsForFile($user, $file);
		$oldVersion = null;
		foreach ($versions as $version) {
			// Nextcloud lists the current content as a version, too.
			if ((int)$version->getRevisionId() === $file->getMTime()) {
				continue;
			}
			$handle = $manager->read($version);
			if (is_resource($handle) && stream_get_contents($handle) === $old) {
				$oldVersion = $version;
			}
		}
		self::assertNotNull($oldVersion, 'The previous content must be kept as a version');

		$manager->rollback($oldVersion);
		$file = $this->file($uid, 'a.jpg');
		self::assertSame($old, $file->getContent());
		self::assertSame($this->file($uid, 'a.jpg')->getId(), $file->getId());
	}

	public function testDeleteToTrashAndRestore(): void {
		$uid = $this->createUser();
		$this->loginAsUser($uid);
		$content = self::randomContent(500_000);
		$file = $this->writeFile($uid, 'trash-me.jpg', $content);
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'trash-me.jpg'));

		$this->file($uid, 'trash-me.jpg')->delete();
		self::assertFalse($this->userFolder($uid)->nodeExists('trash-me.jpg'));

		$user = Server::get(IUserManager::class)->get($uid);
		$trash = Server::get(ITrashManager::class);
		$items = array_values(array_filter($trash->listTrashRoot($user), static fn ($item): bool => $item->getName() === 'trash-me.jpg'));
		self::assertCount(1, $items);
		$trash->restoreItem($items[0]);

		$restored = $this->file($uid, 'trash-me.jpg');
		$this->assertPlaceholder($restored);
		self::assertSame($content, $restored->getContent());
	}

	public function testFilesScanLeavesColdFilesUntouched(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'Photos/a.jpg', self::randomContent(400_000));
		$this->age($file);
		$this->tier();
		$before = $this->cacheEntry($this->file($uid, 'Photos/a.jpg'));

		$scanner = new \OC\Files\Utils\Scanner($uid, Server::get(IDBConnection::class), Server::get(IEventDispatcher::class), Server::get(LoggerInterface::class));
		$scanner->scan('/' . $uid . '/files');

		self::assertSame($before, $this->cacheEntry($this->file($uid, 'Photos/a.jpg')));
		$this->assertPlaceholder($this->file($uid, 'Photos/a.jpg'));
	}
}

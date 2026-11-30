<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Service\PlaceholderProvider;
use OCA\NcTier\Tests\Integration\Support\SftpClient;
use OCP\Server;

/**
 * External storages of type Local are wrapped too (design §6.1): a cold file
 * copied there stays a sparse placeholder, and the sweep finds it there, so
 * its object is kept (§9.2).
 */
final class ExternalStorageTest extends IntegrationTestCase {
	private string $externalDir;
	private ?string $mountId = null;

	protected function setUp(): void {
		parent::setUp();
		$this->settings->set('gc_retention_days', '0');
		$this->settings->set('remote_trash_days', '1');
		$this->externalDir = '/srv/nas/external-' . bin2hex(random_bytes(4));
		mkdir($this->externalDir, 0770, true);
	}

	protected function tearDown(): void {
		if ($this->mountId !== null) {
			$this->occ('files_external:delete', '--yes', $this->mountId);
		}
		self::removeTree($this->externalDir);
		parent::tearDown();
	}

	public function testColdFileCopiedToALocalExternalStorageStaysAPlaceholderAndKeepsItsObject(): void {
		$uid = $this->createUser();
		$this->mountExternalStorage('/Shelf', $uid);
		$content = self::randomContent(500_000);
		$original = $this->coldFile($uid, 'a.jpg', $content);

		$this->loginAsUser($uid);
		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/Shelf/a.jpg');

		$physical = $this->externalDir . '/a.jpg';
		$copied = Server::get(PlaceholderProvider::class)->files()->readFromPath($physical);
		self::assertNotNull($copied, 'The copy must be a placeholder, not a download of the whole file');
		self::assertTrue($copied->sameObjectAs($original));
		self::assertLessThan(256 * 1024, PlaceholderFile::allocatedBytes($physical), 'and a sparse one');
		self::assertSame($content, $this->file($uid, 'Shelf/a.jpg')->getContent());

		// Only the copy on the external storage refers to the object now.
		$this->deletePermanently($uid, 'a.jpg');
		for ($i = 0; $i < 3; $i++) {
			[$sweep, $gc] = $this->sweepAndCollect();
			self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
			self::assertSame(0, $gc->trashed, 'The copy on the external storage still needs the object');
		}
		self::assertContains($physical, $sweep->placeholderSample);
		self::assertFileExists($this->objectPath($original));
		self::assertSame($content, $this->file($uid, 'Shelf/a.jpg')->getContent());
	}

	/**
	 * recall --all brings back the files in home folders and in external
	 * storages alike: the sweep that follows finds nothing left.
	 */
	public function testRecallAllBringsBackColdFilesInExternalStorages(): void {
		$uid = $this->createUser();
		$this->mountExternalStorage('/Shelf', $uid);
		$this->coldFile($uid, 'a.jpg', $content = self::randomContent(300_000));
		$this->loginAsUser($uid);
		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/Shelf/a.jpg');
		$this->logout();
		self::assertNotNull(Server::get(PlaceholderProvider::class)->files()->readFromPath($this->externalDir . '/a.jpg'), 'A placeholder in the external storage');

		$tester = new \Symfony\Component\Console\Tester\CommandTester(Server::get(\OCA\NcTier\Command\Recall::class));
		$code = $tester->execute(['--all' => true]);

		self::assertSame(0, $code, $tester->getDisplay());
		self::assertStringContainsString('can now be disabled', $tester->getDisplay());
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertNull(Server::get(PlaceholderProvider::class)->files()->readFromPath($this->externalDir . '/a.jpg'));
		self::assertTrue($content === file_get_contents($this->externalDir . '/a.jpg'), 'Its content is back in the external storage');
	}

	/**
	 * A cold file in an external storage comes back when asked for, through
	 * the recall queue, like one in a home folder.
	 */
	public function testAColdFileInAnExternalStorageComesBackWhenAskedFor(): void {
		$uid = $this->createUser();
		$this->mountExternalStorage('/Shelf', $uid);
		$this->coldFile($uid, 'a.jpg', $content = self::randomContent(300_000));
		$this->loginAsUser($uid);
		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/Shelf/a.jpg');
		$copy = $this->file($uid, 'Shelf/a.jpg');
		$this->logout();

		self::assertTrue(Server::get(\OCA\NcTier\Service\FileStateService::class)->requestRecall($copy), 'It is cold');
		$this->runJob(\OCA\NcTier\BackgroundJob\RecallJob::class);

		self::assertNull(Server::get(PlaceholderProvider::class)->files()->readFromPath($this->externalDir . '/a.jpg'));
		self::assertTrue($content === file_get_contents($this->externalDir . '/a.jpg'), 'Its content is back in the external storage');
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	/**
	 * Moved into an external storage, a cold file keeps its file id, as
	 * Nextcloud moves the cache entry along: it is cold in the file list at
	 * once. The external storage is a mount of its own, where rename() would
	 * copy every byte: it stays a sparse placeholder all the same, with
	 * its time, and nothing goes to the trash bin. A folder moves alike.
	 */
	public function testColdFilesMovedIntoAnExternalStorageOnAnotherMount(): void {
		$uid = $this->createUser();
		$this->mountExternalStorage('/Shelf', $uid);
		$this->coldFile($uid, 'a.jpg', $content = self::randomContent(300_000));
		$this->coldFile($uid, 'Album/b.jpg', $inFolder = self::randomContent(300_000));
		$this->loginAsUser($uid);
		$fileId = $this->file($uid, 'a.jpg')->getId();
		$mtime = filemtime($this->physicalPath($this->file($uid, 'a.jpg')));
		// /srv/nas is a mount of its own, like a NAS or a disk would be.

		$this->file($uid, 'a.jpg')->move($this->userFolder($uid)->getPath() . '/Shelf/a.jpg');
		$this->userFolder($uid)->get('Album')->move($this->userFolder($uid)->getPath() . '/Shelf/Album');
		$moved = $this->file($uid, 'Shelf/a.jpg');

		self::assertSame($fileId, $moved->getId(), 'The same file id');
		$row = Server::get(\OCA\NcTier\Db\FileIndex::class)->get($moved->getId());
		self::assertSame(\OCA\NcTier\Db\FileState::COLD, $row?->state, 'Indexed as cold');
		self::assertSame('cold', Server::get(\OCA\NcTier\Service\FileStateService::class)->describe($moved)['state']);
		foreach (['a.jpg', 'Album/b.jpg'] as $path) {
			self::assertNotNull(Server::get(PlaceholderProvider::class)->files()->readFromPath($this->externalDir . '/' . $path), $path . ' is a placeholder');
			self::assertLessThan(256 * 1024, PlaceholderFile::allocatedBytes($this->externalDir . '/' . $path), $path . ' is sparse');
		}
		self::assertSame($mtime, filemtime($this->externalDir . '/a.jpg'), 'Its time');
		self::assertSame($content, $moved->getContent());
		self::assertSame($inFolder, $this->file($uid, 'Shelf/Album/b.jpg')->getContent());
		self::assertFalse($this->userFolder($uid)->nodeExists('a.jpg'));
		self::assertFalse($this->userFolder($uid)->nodeExists('Album'));
		$user = Server::get(\OCP\IUserManager::class)->get($uid);
		self::assertSame([], Server::get(\OCA\Files_Trashbin\Trash\ITrashManager::class)->listTrashRoot($user), 'Nothing in the trash bin');
	}

	/**
	 * The root of an external storage, whose path in its storage is empty,
	 * is a folder like any other: a ZIP download of it is checked for cold
	 * files, and keeping it local covers and brings back the files in it.
	 */
	public function testTheRootOfAnExternalStorageIsAFolderLikeAnyOther(): void {
		$uid = $this->createUser();
		$this->mountExternalStorage('/Shelf', $uid);
		$this->coldFile($uid, 'a.jpg', $content = self::randomContent(300_000));
		$this->loginAsUser($uid);
		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/Shelf/a.jpg');
		$shelf = $this->userFolder($uid)->get('Shelf');
		self::assertInstanceOf(\OCP\Files\Folder::class, $shelf);
		$copy = $this->file($uid, 'Shelf/a.jpg');
		$states = Server::get(\OCA\NcTier\Service\FileStateService::class);

		self::assertSame($copy->getId(), $states->aColdFileIn($shelf, []), 'A ZIP download of it is checked for cold files');

		$states->setPinned($shelf, $uid, true);
		self::assertTrue(Server::get(\OCA\NcTier\Db\PinRepository::class)->keepsLocalById($copy->getId()), 'It covers the files in it');
		self::assertSame('Shelf', $states->describe($copy)['pinnedVia']);
		self::assertTrue(Server::get(\OCA\NcTier\Db\RecallQueue::class)->isQueued($copy->getId()), 'The cold file in it comes back');
		$this->logout();
		$this->runJob(\OCA\NcTier\BackgroundJob\RecallJob::class);
		self::assertTrue($content === file_get_contents($this->externalDir . '/a.jpg'));
	}

	/**
	 * Storages that are not Local (here an SFTP external storage) are not
	 * wrapped: a cold file copied there arrives as its real content.
	 */
	public function testCopyToANonLocalExternalStorageCarriesTheRealContent(): void {
		$uid = $this->createUser();
		$root = '/config/external-' . bin2hex(random_bytes(4));
		$sftp = SftpClient::connect('sftp-shell', 2222);
		self::assertTrue($sftp->login('nas', 'nas-password'));
		self::assertTrue($sftp->mkdir($root));
		$output = $this->occ('files_external:create', '/Remote', 'sftp', 'password::password',
			'-c', 'host=sftp-shell:2222', '-c', 'root=' . $root, '-c', 'user=nas', '-c', 'password=nas-password');
		self::assertSame(1, preg_match('/id (\d+)/', $output, $match), $output);
		$this->mountId = $match[1];
		$this->occ('files_external:applicable', '--add-user=' . $uid, $this->mountId);
		$content = self::randomContent(300_000);
		$this->coldFile($uid, 'a.jpg', $content);

		$this->loginAsUser($uid);
		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/Remote/a.jpg');

		self::assertNull($this->file($uid, 'Remote/a.jpg')->getStorage()->getInstanceOfStorage(\OCA\NcTier\Storage\TieringWrapper::class), 'Not wrapped');
		self::assertTrue($content === $sftp->get($root . '/a.jpg'), 'The SFTP server holds the real content');
		$sftp->delete($root, true);
	}

	private function mountExternalStorage(string $mountPoint, string $uid): void {
		$output = $this->occ('files_external:create', $mountPoint, 'local', 'null::null', '-c', 'datadir=' . $this->externalDir);
		self::assertSame(1, preg_match('/id (\d+)/', $output, $match), $output);
		$this->mountId = $match[1];
		$this->occ('files_external:applicable', '--add-user=' . $uid, $this->mountId);
	}
}

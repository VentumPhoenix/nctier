<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\Files_Versions\Versions\IVersionManager;
use OCA\NcTier\Command\Recall;
use OCA\NcTier\Service\PlaceholderProvider;
use OCA\NcTier\Service\Settings;
use OCP\IUserManager;
use OCP\Server;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The way back (design §10.5): `occ nctier:recall --all` must leave no cold
 * file anywhere, so that the app can be disabled safely.
 */
final class RemovalTest extends IntegrationTestCase {
	public function testRecallAllBringsBackEveryFileIncludingTrashBinAndVersions(): void {
		$uid = $this->createUser();
		$this->loginAsUser($uid);
		$plain = $this->writeFile($uid, 'Photos/a.jpg', $contentA = self::randomContent(300_000));
		$versioned = $this->writeFile($uid, 'Photos/v.jpg', $oldContent = self::randomContent(250_000));
		$trashed = $this->writeFile($uid, 't.jpg', $contentT = self::randomContent(200_000));
		foreach ([$plain, $versioned, $trashed] as $file) {
			$this->age($file);
		}
		$this->tier();
		$this->file($uid, 'Photos/a.jpg')->copy($this->userFolder($uid)->getPath() . '/copy.jpg');
		$this->file($uid, 'Photos/v.jpg')->putContent('the current version');
		$this->file($uid, 't.jpg')->delete();
		self::assertGreaterThanOrEqual(4, count($this->placeholdersInHome($uid)), 'Placeholders in files, versions and trash bin');

		$tester = new CommandTester(Server::get(Recall::class));
		$code = $tester->execute(['--all' => true]);

		self::assertSame(0, $code, $tester->getDisplay());
		self::assertSame([], $this->placeholdersInHome($uid), 'No placeholder may be left, not in the trash bin or the versions either');
		self::assertStringContainsString('can now be disabled', $tester->getDisplay());
		self::assertSame(Settings::MODE_OFF, $this->settings->mode(), 'Nothing may go cold again afterwards');

		self::assertSame($contentA, $this->file($uid, 'Photos/a.jpg')->getContent());
		self::assertSame($contentA, $this->file($uid, 'copy.jpg')->getContent());
		$user = Server::get(IUserManager::class)->get($uid);
		$versions = Server::get(IVersionManager::class);
		$current = $this->file($uid, 'Photos/v.jpg');
		$old = array_filter($versions->getVersionsForFile($user, $current), static function ($version) use ($versions, $current, $oldContent): bool {
			if ((int)$version->getRevisionId() === $current->getMTime()) {
				return false;
			}
			$handle = $versions->read($version);
			return is_resource($handle) && stream_get_contents($handle) === $oldContent;
		});
		self::assertCount(1, $old);
		$trash = Server::get(ITrashManager::class);
		$items = array_values(array_filter($trash->listTrashRoot($user), static fn ($item): bool => $item->getName() === 't.jpg'));
		self::assertCount(1, $items);
		$trash->restoreItem($items[0]);
		self::assertSame($contentT, $this->file($uid, 't.jpg')->getContent());
	}

	/**
	 * With symbolic links allowed (localstorage.allowsymlinks), Nextcloud
	 * serves and tiers files behind one, also outside every home folder, and
	 * the sweep follows links: so does recall --all.
	 */
	public function testRecallAllFollowsSymbolicLinksWhereNextcloudDoes(): void {
		$config = Server::get(\OCP\IConfig::class);
		$config->setSystemValue('localstorage.allowsymlinks', true);
		$outside = '/srv/nas/linked-' . bin2hex(random_bytes(4));
		mkdir($outside, 0770, true);
		try {
			$uid = $this->createUser();
			$home = rtrim((string)Server::get(IUserManager::class)->get($uid)?->getHome(), '/');
			// The home folder of a new user exists only once it is used.
			if (!is_dir($home . '/files')) {
				mkdir($home . '/files', 0770, true);
			}
			self::assertTrue(symlink($outside, $home . '/files/Linked'));
			$this->scanFiles($uid);
			$file = $this->writeFile($uid, 'Linked/a.jpg', $content = self::randomContent(300_000));
			$this->age($file);
			$this->tier();
			self::assertNotNull(Server::get(PlaceholderProvider::class)->files()->readFromPath($outside . '/a.jpg'), 'Cold behind the link');
			// A link whose target is gone is passed by.
			self::assertTrue(symlink($outside . '/gone.jpg', $home . '/files/Dangling.jpg'));

			$tester = new CommandTester(Server::get(Recall::class));
			self::assertSame(0, $tester->execute(['--all' => true]), $tester->getDisplay());
			self::assertNull(Server::get(PlaceholderProvider::class)->files()->readFromPath($outside . '/a.jpg'));
			self::assertTrue($content === file_get_contents($outside . '/a.jpg'), 'Brought back behind the link');
		} finally {
			$config->deleteSystemValue('localstorage.allowsymlinks');
			self::removeTree($outside);
		}
	}

	public function testRecallAllRefusesWhenTheDiskCannotHoldEverything(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$this->age($file);
		$this->tier();
		// More free space than any disk has.
		$this->settings->set('min_free_mib', (string)(1024 ** 3));

		$tester = new CommandTester(Server::get(Recall::class));
		$code = $tester->execute(['--all' => true]);

		self::assertSame(1, $code);
		self::assertStringContainsString('Not enough space', $tester->getDisplay());
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame(Settings::MODE_ACTIVE, $this->settings->mode(), 'A refused run changes nothing');
	}

	/**
	 * Every placeholder below a user's home directory, as paths relative to it.
	 *
	 * @return list<string>
	 */
	private function placeholdersInHome(string $uid): array {
		$home = rtrim((string)Server::get(IUserManager::class)->get($uid)?->getHome(), '/');
		$files = Server::get(PlaceholderProvider::class)->files();
		$found = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($home, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $entry) {
			/** @var \SplFileInfo $entry */
			if ($entry->isFile() && $files->readFromPath($entry->getPathname()) !== null) {
				$found[] = substr($entry->getPathname(), strlen($home) + 1);
			}
		}
		sort($found);
		return $found;
	}
}

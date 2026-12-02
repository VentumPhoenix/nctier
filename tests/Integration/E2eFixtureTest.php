<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Service\FileStateService;
use OCA\NcTier\Service\RecallService;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Server;

/**
 * Not a test of its own: prepares what the browser tests in tests/e2e
 * look at, and leaves it in place (dev/test-e2e.sh runs it, then the
 * browser, then removes the user).
 */
final class E2eFixtureTest extends IntegrationTestCase {
	public const USER = 'e2e-user';
	/** The same, for a user whose language is German. */
	public const USER_DE = 'e2e-user-de';
	public const PASSWORD = 'E2e-Password-7!x';

	protected function setUp(): void {
		if (getenv('NCTIER_E2E') !== '1') {
			self::markTestSkipped('Only for dev/test-e2e.sh');
		}
		parent::setUp();
	}

	protected function tearDown(): void {
		// Keep the user, the files and the store for the browser.
		$this->settings->set('fault_points', '');
	}

	/**
	 * A photo from Nextcloud's skeleton, so that screenshots show pictures
	 * (dev/screenshots.sh); noise where there is none.
	 */
	private static function picture(string $name): string {
		$path = \OC::$SERVERROOT . '/core/skeleton/Photos/' . $name;
		return is_file($path) ? (string)file_get_contents($path) : self::photo();
	}

	public function testPrepareFilesForTheBrowser(): void {
		$users = Server::get(IUserManager::class);
		$users->get(self::USER)?->delete();
		$users->createUser(self::USER, self::PASSWORD);
		$cold = $this->writeFile(self::USER, 'Holiday/cold.jpg', self::picture('Vineyard.jpg'));
		$this->writeFile(self::USER, 'Holiday/hot.jpg', self::picture('Frog.jpg'));
		$pinned = $this->writeFile(self::USER, 'Holiday/pinned.jpg', self::picture('Toucan.jpg'));
		$this->writeFile(self::USER, 'Holiday/notes.txt', self::randomContent(100_000));
		$this->age($cold);
		// For the card "Where the data is" of the admin page: a video only on
		// the NAS, and one brought back, on this server and on the NAS.
		$this->age($this->writeFile(self::USER, 'Videos/Summer.mp4', self::randomContent(24 * 1024 * 1024)));
		$this->age($this->writeFile(self::USER, 'Videos/Birthday.mp4', self::randomContent(8 * 1024 * 1024)));
		$users->get(self::USER_DE)?->delete();
		$users->createUser(self::USER_DE, self::PASSWORD);
		Server::get(IConfig::class)->setUserValue(self::USER_DE, 'core', 'lang', 'de');
		$this->age($this->writeFile(self::USER_DE, 'Urlaub/kalt.jpg', self::picture('Birdie.jpg')));
		$this->tier();
		self::assertTrue(Server::get(RecallService::class)->recallFile($this->file(self::USER, 'Videos/Birthday.mp4')->getId(), false)->isDone());
		Server::get(FileStateService::class)->setPinned($this->file(self::USER, 'Holiday/pinned.jpg'), self::USER, true);
		// The admin page shows the defaults.
		$this->settings->set('mimetypes', '');
		$this->settings->set('use_fs_atime', '');

		$this->assertPlaceholder($this->file(self::USER, 'Holiday/cold.jpg'));
		$this->assertPlaceholder($this->file(self::USER_DE, 'Urlaub/kalt.jpg'));
		$this->assertNotPlaceholder($this->file(self::USER, 'Holiday/hot.jpg'));
		self::assertNotNull($pinned);
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCP\IConfig;
use OCP\Server;

/**
 * Server-side encryption switched on after files went cold, with the real
 * encryption app (design §14): nctier does not support it, but nothing may
 * be lost. Tiering stops, cold files stay readable, copied and versioned,
 * and `occ nctier:recall --all` still brings everything back so that the
 * app can be removed.
 *
 * Everything after switching encryption on goes through occ and HTTP, as
 * an administrator and users would: this process loaded Nextcloud before.
 * It changes the instance for good, so it runs only in one of its own:
 * NCTIER_ENCRYPTION=1 (CI job "encryption").
 */
final class EncryptionTest extends IntegrationTestCase {
	use HttpClient;

	protected function setUp(): void {
		if (getenv('NCTIER_ENCRYPTION') !== '1') {
			self::markTestSkipped('Switches server-side encryption on for good: only with NCTIER_ENCRYPTION=1 in an instance of its own');
		}
		parent::setUp();
	}

	public function testNothingIsLostWhenServerSideEncryptionIsSwitchedOn(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'cold.jpg', $cold = self::randomContent(300_000));
		$this->coldFile($uid, 'edited.jpg', $edited = self::randomContent(300_000));
		$editedId = $this->file($uid, 'edited.jpg')->getId();
		// The same for a file that never went cold, to tell Nextcloud's own
		// behaviour from nctier's.
		$hotId = $this->writeFile($uid, 'hot.txt', $hot = self::randomContent(300_000))->getId();

		$this->occ('app:enable', 'encryption');
		$this->occ('encryption:enable');
		self::assertStringContainsString('enabled: true', $this->occ('encryption:status'));

		// Reading, also through a copy.
		self::assertTrue($cold === $this->dav('GET', $uid, 'cold.jpg')['body'], 'A cold file reads back');
		self::assertSame(201, $this->dav('COPY', $uid, 'cold.jpg', null, ['Destination' => $this->davUrl($uid, 'copy.jpg')])['status']);
		self::assertTrue($cold === $this->dav('GET', $uid, 'copy.jpg')['body'], 'Its copy reads back');

		// Overwriting: the new content is encrypted, the old one stays a version.
		self::assertSame(204, $this->dav('PUT', $uid, 'edited.jpg', $new = self::randomContent(200_000))['status']);
		self::assertTrue($new === $this->dav('GET', $uid, 'edited.jpg')['body']);
		self::assertTrue($this->file($uid, 'edited.jpg')->isEncrypted(), 'New content is encrypted');
		self::assertSame(204, $this->dav('PUT', $uid, 'hot.txt', 'edited')['status']);
		// Nextcloud flags a version it copies after encryption was switched on
		// as encrypted, although the content is not: an old version of a file
		// written before cannot be read through Nextcloud, cold or not. nctier
		// changes nothing there, and the content stays intact (checked below).
		self::assertSame(
			in_array($hot, $this->versionContents($uid, $hotId), true),
			in_array($edited, $this->versionContents($uid, $editedId), true),
			'An old version of a cold file reads like one of a file that never went cold',
		);

		// Tiering stops, also when forced.
		self::assertStringContainsString('encryption', $this->occ('nctier:tier', '--force'));

		// The way out: everything comes back, and reads back.
		$this->occ('nctier:recall', '--all');
		foreach (['cold.jpg' => $cold, 'copy.jpg' => $cold, 'edited.jpg' => $new] as $path => $content) {
			$this->assertNotPlaceholder($this->file($uid, $path));
			self::assertTrue($content === $this->dav('GET', $uid, $path)['body'], $path . ' reads back after recall --all');
		}
		$versions = glob(Server::get(IConfig::class)->getSystemValueString('datadirectory') . '/' . $uid . '/files_versions/edited.jpg.v*') ?: [];
		self::assertCount(1, $versions);
		self::assertTrue($edited === file_get_contents($versions[0]), 'The old version came back from the NAS, whole');
	}

	/**
	 * The contents of a file's earlier versions that can be read the way the
	 * Files app reads them: from WebDAV.
	 *
	 * @return list<string>
	 */
	private function versionContents(string $uid, int $fileId): array {
		$url = self::$base . '/remote.php/dav/versions/' . rawurlencode($uid) . '/versions/' . $fileId;
		$listing = $this->request('PROPFIND', $url, $uid, null, ['Depth' => '1']);
		self::assertSame(207, $listing['status'], $listing['body']);
		preg_match_all('#<d:href>([^<]+)</d:href>#', $listing['body'], $match);
		$contents = [];
		foreach ($match[1] as $href) {
			if (rtrim($href, '/') === rtrim((string)parse_url($url, PHP_URL_PATH), '/')) {
				continue;
			}
			$response = $this->request('GET', self::$base . $href, $uid);
			if ($response['status'] === 200) {
				$contents[] = $response['body'];
			}
		}
		return $contents;
	}
}

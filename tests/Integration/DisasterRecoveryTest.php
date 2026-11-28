<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Service\ManifestService;
use OCP\Server;

/**
 * The server is lost; only the NAS is left (design §10.4). The restore tool
 * must rebuild the cold files from what the app itself wrote to the store,
 * without Nextcloud.
 */
final class DisasterRecoveryTest extends IntegrationTestCase {
	private string $output;

	protected function setUp(): void {
		parent::setUp();
		$this->output = sys_get_temp_dir() . '/nctier-restored-' . bin2hex(random_bytes(4));
	}

	protected function tearDown(): void {
		self::removeTree($this->output);
		parent::tearDown();
	}

	public function testRestoreToolRebuildsColdFilesFromWhatTheAppWroteToTheNas(): void {
		$uid = $this->createUser();
		$this->loginAsUser($uid);
		$files = [
			'Photos/2019/Strand am Meer – Überblick.jpg' => self::randomContent(300_000),
			'video.mp4' => self::randomContent(400_000),
			'original.jpg' => self::randomContent(250_000),
			'v.jpg' => $oldVersion = self::randomContent(220_000),
		];
		foreach ($files as $path => $content) {
			$this->age($this->writeFile($uid, $path, $content));
		}
		$this->writeFile($uid, 'recent.jpg', self::randomContent(200_000));
		$this->tier();
		$mtime = $this->file($uid, 'video.mp4')->getMTime();
		// A copy whose original is gone, and a cold file overwritten since.
		$this->file($uid, 'original.jpg')->copy($this->userFolder($uid)->getPath() . '/copy.jpg');
		$this->deletePermanently($uid, 'original.jpg');
		$this->file($uid, 'v.jpg')->putContent('new content, never on the NAS');

		self::assertGreaterThan(0, Server::get(ManifestService::class)->write());
		exec('python3 ' . escapeshellarg(\OC::$SERVERROOT . '/custom_apps/nctier/tools/nctier-restore.py') . ' '
			. escapeshellarg($this->storeDir) . ' ' . escapeshellarg($this->output) . ' 2>&1', $lines, $code);
		self::assertSame(0, $code, implode("\n", $lines));

		$restored = $this->output . '/' . $uid . '/files/';
		self::assertTrue($files['Photos/2019/Strand am Meer – Überblick.jpg'] === @file_get_contents($restored . 'Photos/2019/Strand am Meer – Überblick.jpg'));
		self::assertTrue($files['video.mp4'] === @file_get_contents($restored . 'video.mp4'));
		self::assertSame($mtime, filemtime($restored . 'video.mp4'));
		self::assertFileDoesNotExist($restored . 'v.jpg', 'Its current content never went to the NAS; the old one must not take its place');
		self::assertFileDoesNotExist($restored . 'recent.jpg');

		// Data no manifest entry names comes back too, at the path it had
		// when it was uploaded.
		$unlisted = $this->output . '/_unlisted/' . $uid . '/files/';
		self::assertTrue($files['original.jpg'] === @file_get_contents($unlisted . 'original.jpg'), 'The data of the copy must not be lost');
		self::assertTrue($oldVersion === @file_get_contents($unlisted . 'v.jpg'), 'The old version must not be lost');
	}
}

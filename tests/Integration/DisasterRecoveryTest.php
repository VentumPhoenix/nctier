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
	use HttpClient;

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
			'Odd/Notiz #3 – 100% fertig? 🎉 a+b=c.jpg' => self::randomContent(210_000),
		];
		foreach ($files as $path => $content) {
			$this->age($this->writeFile($uid, $path, $content));
		}
		// A Mac sends "é" as "e" and a combining accent; whatever name
		// Nextcloud keeps, the restore must give it back once, the same.
		$decomposed = self::randomContent(230_000);
		self::assertSame(201, $this->dav('PUT', $uid, "Cafe\u{0301} cre\u{0300}me.jpg", $decomposed)['status']);
		$kept = $this->userFolder($uid)->getDirectoryListing();
		$cafe = array_values(array_filter($kept, static fn ($node): bool => str_starts_with($node->getName(), 'Caf')));
		self::assertCount(1, $cafe);
		$cafeName = $cafe[0]->getName();
		$this->age($this->file($uid, $cafeName));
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
		self::assertTrue($files['Odd/Notiz #3 – 100% fertig? 🎉 a+b=c.jpg'] === @file_get_contents($restored . 'Odd/Notiz #3 – 100% fertig? 🎉 a+b=c.jpg'));
		self::assertSame([$cafeName], array_values(array_filter(scandir($restored) ?: [], static fn (string $name): bool => str_starts_with($name, 'Caf'))),
			'Once, under the name Nextcloud keeps');
		self::assertTrue($decomposed === @file_get_contents($restored . $cafeName));
		self::assertTrue($files['video.mp4'] === @file_get_contents($restored . 'video.mp4'));
		self::assertSame($mtime, filemtime($restored . 'video.mp4'));
		self::assertTrue($files['original.jpg'] === @file_get_contents($restored . 'copy.jpg'), 'The copy comes back under its own name');
		self::assertFileDoesNotExist($restored . 'v.jpg', 'Its current content never went to the NAS; the old one must not take its place');
		self::assertFileDoesNotExist($restored . 'recent.jpg');

		// Data no manifest entry names comes back too, at the path it had
		// when it was uploaded.
		$unlisted = $this->output . '/_unlisted/' . $uid . '/files/';
		self::assertTrue($oldVersion === @file_get_contents($unlisted . 'v.jpg'), 'The old version must not be lost');
	}
}

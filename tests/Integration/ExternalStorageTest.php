<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Service\PlaceholderProvider;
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

	private function mountExternalStorage(string $mountPoint, string $uid): void {
		$output = $this->occ('files_external:create', $mountPoint, 'local', 'null::null', '-c', 'datadir=' . $this->externalDir);
		self::assertSame(1, preg_match('/id (\d+)/', $output, $match), $output);
		$this->mountId = $match[1];
		$this->occ('files_external:applicable', '--add-user=' . $uid, $this->mountId);
	}
}

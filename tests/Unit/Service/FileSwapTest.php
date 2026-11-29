<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Service;

use OCA\NcTier\Service\ConcurrentModificationException;
use OCA\NcTier\Service\FileSwap;
use OCA\NcTier\Tests\Unit\TempDirTrait;
use PHPUnit\Framework\TestCase;

/**
 * The atomic swap of an eviction and its safety net against writers that
 * bypass Nextcloud's locking (design §7.2, step 6).
 */
final class FileSwapTest extends TestCase {
	use TempDirTrait;

	protected function tearDown(): void {
		$this->removeTempDir();
	}

	/**
	 * The rename gives the replaced inode a new ctime, as its link count
	 * drops: that is no write, so the swap goes through.
	 */
	public function testAFileThatNobodyTouchesIsReplaced(): void {
		[$target, $temp, $stat] = $this->oldFileAndItsReplacement();

		FileSwap::replace($temp, $target, $stat);

		self::assertSame('placeholder', file_get_contents($target));
		self::assertFileDoesNotExist($temp);
	}

	public function testAWriteBeforeTheSwapIsRefused(): void {
		[$target, $temp, $stat] = $this->oldFileAndItsReplacement();
		file_put_contents($target, 'changed', FILE_APPEND);

		$refused = false;
		try {
			FileSwap::replace($temp, $target, $stat);
		} catch (ConcurrentModificationException) {
			$refused = true;
		}
		self::assertTrue($refused, 'A changed file must not be replaced');
		self::assertSame(str_repeat('a', 4096) . 'changed', file_get_contents($target));
	}

	/**
	 * A writer that still holds the old file open writes to it right after
	 * the rename: its data is put back in place of the placeholder.
	 */
	public function testAWriteAroundTheSwapIsPutBack(): void {
		[$target, $temp, $stat] = $this->oldFileAndItsReplacement();
		$writer = fopen($target, 'r+b');

		$putBack = false;
		try {
			FileSwap::replace($temp, $target, $stat, static function () use ($writer): void {
				fseek($writer, 0, SEEK_END);
				fwrite($writer, 'late');
				fflush($writer);
			});
		} catch (ConcurrentModificationException) {
			$putBack = true;
		} finally {
			fclose($writer);
		}
		self::assertTrue($putBack, 'A file written around the swap must be put back');
		self::assertSame(str_repeat('a', 4096) . 'late', file_get_contents($target));
	}

	/**
	 * A file last changed a day ago, whose inode was last changed in an
	 * earlier second than now, and a replacement for it.
	 *
	 * @return array{0: string, 1: string, 2: array{ino: int, size: int, mtime: int, ctime: int, mode: int, nlink: int}}
	 */
	private function oldFileAndItsReplacement(): array {
		$target = $this->tempDir() . '/a.jpg';
		file_put_contents($target, str_repeat('a', 4096));
		touch($target, time() - 86400);
		$stat = FileSwap::lstat($target);
		self::assertNotNull($stat);
		// Into the next second of the file system's clock, which can lag
		// behind time() by a few milliseconds, so that a new ctime shows.
		$temp = $this->tempDir() . '/.a.jpg.nctier-tmp';
		do {
			usleep(20_000);
			file_put_contents($temp, 'placeholder');
			clearstatcache(true, $temp);
		} while ((int)filectime($temp) <= $stat['ctime']);
		return [$target, $temp, $stat];
	}
}

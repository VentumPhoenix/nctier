<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Placeholder;

use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCA\NcTier\Tests\Unit\TempDirTrait;
use PHPUnit\Framework\TestCase;

final class PlaceholderFileTest extends TestCase {
	use TempDirTrait;

	private PlaceholderFile $files;

	protected function setUp(): void {
		$this->files = new PlaceholderFile(new PlaceholderFormat(str_repeat('s', 32)));
	}

	protected function tearDown(): void {
		$this->removeTempDir();
	}

	public function testCreateTempProducesSparseVerifiedPlaceholder(): void {
		$target = $this->tempDir() . '/photo.jpg';
		$placeholder = PlaceholderFormatTest::samplePlaceholder(50 * 1024 * 1024);

		$temp = $this->files->createTemp($target, $placeholder, 1_600_000_000, 0640);

		self::assertSame(dirname($target), dirname($temp));
		self::assertTrue(PlaceholderFile::isTempName(basename($temp)));
		self::assertStringEndsWith('.part', $temp);
		self::assertFileDoesNotExist($target);
		clearstatcache();
		self::assertSame(50 * 1024 * 1024, filesize($temp));
		self::assertSame(1_600_000_000, filemtime($temp));
		self::assertSame(0640, fileperms($temp) & 0777);
		self::assertEquals($placeholder, $this->files->readFromPath($temp));

		$allocated = PlaceholderFile::allocatedBytes($temp);
		self::assertNotNull($allocated);
		self::assertLessThan(1024 * 1024, $allocated, 'Placeholder must be sparse');
	}

	public function testNormalFilesAreNotPlaceholders(): void {
		$path = $this->tempDir() . '/normal.bin';
		$this->writeRandomFile($path, 200_000);
		self::assertNull($this->files->readFromPath($path));
	}

	public function testSmallFilesAreNeverPlaceholders(): void {
		$path = $this->tempDir() . '/small.bin';
		// Even a file that starts with the magic is ignored below the minimum size.
		file_put_contents($path, PlaceholderFormat::MAGIC . str_repeat("\0", 100));
		self::assertNull($this->files->readFromPath($path));
	}

	public function testDamagedPlaceholderIsReported(): void {
		$target = $this->tempDir() . '/x.mp4';
		$temp = $this->files->createTemp($target, PlaceholderFormatTest::samplePlaceholder(), 1_600_000_000, 0644);
		$handle = fopen($temp, 'r+b');
		fseek($handle, 200);
		fwrite($handle, 'X');
		fclose($handle);

		$this->expectException(InvalidPlaceholderException::class);
		$this->files->readFromPath($temp);
	}

	public function testSizeMismatchIsReported(): void {
		$target = $this->tempDir() . '/x.mp4';
		$temp = $this->files->createTemp($target, PlaceholderFormatTest::samplePlaceholder(), 1_600_000_000, 0644);
		$handle = fopen($temp, 'r+b');
		ftruncate($handle, 4_000_000);
		fclose($handle);

		$this->expectException(InvalidPlaceholderException::class);
		$this->files->readFromPath($temp);
	}

	public function testDenseCopyIsStillRecognised(): void {
		// Nextcloud sometimes copies files byte by byte (see design §6.3).
		$target = $this->tempDir() . '/a.jpg';
		$placeholder = PlaceholderFormatTest::samplePlaceholder(3 * 1024 * 1024);
		$temp = $this->files->createTemp($target, $placeholder, 1_600_000_000, 0644);
		$copy = $this->tempDir() . '/copy.jpg';
		file_put_contents($copy, file_get_contents($temp));

		self::assertEquals($placeholder, $this->files->readFromPath($copy));
	}

	public function testReadFromHandleUsesGivenSize(): void {
		$target = $this->tempDir() . '/a.jpg';
		$placeholder = PlaceholderFormatTest::samplePlaceholder();
		$temp = $this->files->createTemp($target, $placeholder, 1_600_000_000, 0644);
		$handle = fopen($temp, 'rb');
		fseek($handle, 1234);
		self::assertEquals($placeholder, $this->files->readFromHandle($handle, $placeholder->size));
		fclose($handle);
	}

	public function testTempNamesAreRecognisedOnlyWithFullPattern(): void {
		self::assertTrue(PlaceholderFile::isTempName('.photo.jpg.nctier-0123456789ab.part'));
		self::assertFalse(PlaceholderFile::isTempName('photo.jpg.nctier-0123456789ab.part'));
		self::assertFalse(PlaceholderFile::isTempName('.photo.jpg.part'));
		self::assertFalse(PlaceholderFile::isTempName('.photo.jpg.nctier-0123456789ab.part.jpg'));
	}

	/**
	 * Content saved from a concurrent write is no temporary file, which the
	 * sweep would remove when old, but a finding to report.
	 */
	public function testRestoredContentIsToldApartFromTemporaryFiles(): void {
		$restored = basename(PlaceholderFile::restorePathFor($this->tempDir() . '/photo.jpg'));
		self::assertTrue(PlaceholderFile::isRestoreName($restored));
		self::assertFalse(PlaceholderFile::isTempName($restored));
		$temp = basename(PlaceholderFile::tempPathFor($this->tempDir() . '/photo.jpg'));
		self::assertFalse(PlaceholderFile::isRestoreName($temp));
		self::assertFalse(PlaceholderFile::isRestoreName('photo.jpg.nctier-restore-0123456789ab.part'));
	}

	public function testLongNamesStayWithinFileNameLimits(): void {
		$long = $this->tempDir() . '/' . str_repeat('ä', 120) . '.jpg';
		$temp = PlaceholderFile::tempPathFor($long);
		self::assertLessThanOrEqual(255, strlen(basename($temp)));
		self::assertTrue(PlaceholderFile::isTempName(basename($temp)));
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Stream;

use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCA\NcTier\Stream\ObjectReadStream;
use OCA\NcTier\Stream\RangeReader;
use OCA\NcTier\Tests\Unit\Placeholder\PlaceholderFormatTest;
use PHPUnit\Framework\TestCase;

/**
 * Videos are often larger than 4 GiB. Sizes and offsets past 32 bits must
 * work everywhere, without moving gigabytes in a test: the placeholder is
 * sparse, and the remote object is generated from its offsets.
 */
final class LargeFileTest extends TestCase {
	private const SIZE = 5 * 1024 * 1024 * 1024 + 12345;

	public function testPlaceholderOfAFileLargerThan4GiB(): void {
		$format = new PlaceholderFormat(str_repeat('k', 32));
		$placeholder = PlaceholderFormatTest::samplePlaceholder(self::SIZE);
		self::assertSame(self::SIZE, $format->decode($format->encode($placeholder))->size);

		$dir = sys_get_temp_dir() . '/nctier-large-' . bin2hex(random_bytes(4));
		mkdir($dir);
		try {
			$files = new PlaceholderFile($format);
			$temp = $files->createTemp($dir . '/movie.mp4', $placeholder, 1_600_000_000, 0644);
			clearstatcache();
			self::assertSame(self::SIZE, filesize($temp));
			self::assertLessThan(1024 * 1024, (int)PlaceholderFile::allocatedBytes($temp), 'Five gigabytes of hole, not of zeros');
			self::assertEquals($placeholder, $files->readFromPath($temp));
			unlink($temp);
		} finally {
			rmdir($dir);
		}
	}

	public function testRangeReadsBeyond4GiB(): void {
		$stream = ObjectReadStream::open(self::generated(), self::SIZE, str_repeat('0', 64));
		self::assertSame(self::SIZE, fstat($stream)['size']);

		foreach ([4 * 1024 ** 3 + 7, self::SIZE - 1000, 2 ** 32 - 3] as $offset) {
			self::assertSame(0, fseek($stream, $offset), (string)$offset);
			self::assertSame($offset, ftell($stream));
			self::assertSame(self::expected($offset, 1000), fread($stream, 1000), 'Bytes at ' . $offset);
		}
		self::assertSame(0, fseek($stream, -10, SEEK_END));
		self::assertSame(self::expected(self::SIZE - 10, 10), fread($stream, 10));
		self::assertSame(-1, fseek($stream, self::SIZE + 1), 'No seeking past the end');
		fclose($stream);
	}

	/**
	 * A remote object whose byte at offset o is (o mod 251).
	 */
	private static function generated(): RangeReader {
		return new class implements RangeReader {
			public function openAt(int $offset) {
				$handle = fopen('php://temp', 'w+b');
				fwrite($handle, LargeFileTest::expected($offset, (int)min(4 * 1024 * 1024, LargeFileTest::totalSize() - $offset)));
				rewind($handle);
				return $handle;
			}
		};
	}

	public static function totalSize(): int {
		return self::SIZE;
	}

	public static function expected(int $offset, int $length): string {
		$bytes = '';
		for ($i = 0; $i < $length; $i++) {
			$bytes .= chr(($offset + $i) % 251);
		}
		return $bytes;
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Stream;

use OCA\NcTier\Stream\ContentMismatchException;
use OCA\NcTier\Stream\ObjectReadStream;
use OCA\NcTier\Stream\RangeReader;
use PHPUnit\Framework\TestCase;

final class ObjectReadStreamTest extends TestCase {
	private static function reader(string $data, ?int &$opens = null): RangeReader {
		$opens = 0;
		return new class($data, $opens) implements RangeReader {
			public function __construct(
				private string $data,
				private ?int &$opens,
			) {
			}

			public function openAt(int $offset) {
				$this->opens++;
				$handle = fopen('php://temp', 'w+b');
				fwrite($handle, substr($this->data, $offset));
				rewind($handle);
				return $handle;
			}
		};
	}

	public function testSequentialReadIsVerified(): void {
		$data = random_bytes(300_000);
		$verified = false;
		$handle = ObjectReadStream::open(self::reader($data), strlen($data), hash('sha256', $data), null, function () use (&$verified): void {
			$verified = true;
		});
		self::assertSame($data, stream_get_contents($handle));
		self::assertTrue(feof($handle));
		fclose($handle);
		self::assertTrue($verified);
	}

	public function testCorruptObjectNeverArrivesComplete(): void {
		$data = random_bytes(300_000);
		$corrupt = $data;
		$corrupt[150_000] = chr(ord($corrupt[150_000]) ^ 0xff);
		$error = null;
		$cause = null;
		$handle = ObjectReadStream::open(self::reader($corrupt), strlen($data), hash('sha256', $data), function (string $message, ?\Throwable $previous) use (&$error, &$cause): void {
			$error = $message;
			$cause = $previous;
		});

		$received = '';
		while (!feof($handle)) {
			$chunk = @fread($handle, 8192);
			if ($chunk === false || $chunk === '') {
				break;
			}
			$received .= $chunk;
		}
		fclose($handle);

		self::assertLessThan(strlen($data), strlen($received), 'The final chunk must be withheld');
		self::assertStringContainsString('SHA-256', (string)$error);
		self::assertInstanceOf(ContentMismatchException::class, $cause, 'Wrong bytes mean a damaged object');
	}

	public function testTruncatedObjectFails(): void {
		$data = random_bytes(100_000);
		$error = null;
		$cause = null;
		$handle = ObjectReadStream::open(self::reader(substr($data, 0, 60_000)), strlen($data), hash('sha256', $data), function (string $message, ?\Throwable $previous) use (&$error, &$cause): void {
			$error = $message;
			$cause = $previous;
		});
		$received = '';
		while (!feof($handle)) {
			$chunk = @fread($handle, 8192);
			if ($chunk === false || $chunk === '') {
				break;
			}
			$received .= $chunk;
		}
		fclose($handle);
		self::assertSame(60_000, strlen($received));
		self::assertStringContainsString('ended after', (string)$error);
		self::assertNotInstanceOf(ContentMismatchException::class, $cause, 'A short read can be a dropped connection, not proof of damage');
	}

	public function testRangeReadsOpenAtOffset(): void {
		$data = random_bytes(1_000_000);
		$opens = 0;
		$handle = ObjectReadStream::open(self::reader($data, $opens), strlen($data), hash('sha256', $data));

		self::assertTrue(stream_get_meta_data($handle)['seekable']);
		self::assertSame(0, fseek($handle, 700_000));
		self::assertSame(substr($data, 700_000, 1000), fread($handle, 1000));
		self::assertSame(0, fseek($handle, 10));
		self::assertSame(substr($data, 10, 20), fread($handle, 20));
		self::assertSame(0, fseek($handle, -5, SEEK_END));
		self::assertSame(substr($data, -5), stream_get_contents($handle));
		fclose($handle);
		self::assertGreaterThanOrEqual(3, $opens);
	}

	public function testSeekBeyondEndFails(): void {
		$data = random_bytes(1000);
		$handle = ObjectReadStream::open(self::reader($data), strlen($data), hash('sha256', $data));
		self::assertSame(-1, fseek($handle, 1001));
		fclose($handle);
	}

	public function testStatReportsSize(): void {
		$data = random_bytes(5000);
		$handle = ObjectReadStream::open(self::reader($data), strlen($data), hash('sha256', $data));
		self::assertSame(5000, fstat($handle)['size']);
		fclose($handle);
	}

	public function testUpstreamExceptionFailsCleanly(): void {
		$reader = new class implements RangeReader {
			public function openAt(int $offset) {
				throw new \RuntimeException('NAS offline');
			}
		};
		$error = null;
		$handle = ObjectReadStream::open($reader, 1000, str_repeat('0', 64), function (string $message) use (&$error): void {
			$error = $message;
		});
		self::assertFalse(@fread($handle, 100));
		fclose($handle);
		self::assertStringContainsString('NAS offline', (string)$error);
	}
}

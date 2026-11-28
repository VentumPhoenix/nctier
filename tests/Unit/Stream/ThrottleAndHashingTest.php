<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Stream;

use OCA\NcTier\Stream\HashingReader;
use OCA\NcTier\Stream\SourceChangedException;
use OCA\NcTier\Stream\Throttle;
use PHPUnit\Framework\TestCase;

final class ThrottleAndHashingTest extends TestCase {
	public function testThrottleSleepsToHoldTheRate(): void {
		$now = 1000.0;
		$slept = 0;
		$throttle = new Throttle(
			1_000_000,
			static function () use (&$now): float {
				return $now;
			},
			static function (int $us) use (&$now, &$slept): void {
				$slept += $us;
				$now += $us / 1_000_000;
			},
		);
		// 5 MB at 1 MB/s with a 1 MB initial burst: about 4 seconds of sleep.
		for ($i = 0; $i < 50; $i++) {
			$throttle->consume(100_000);
		}
		self::assertGreaterThanOrEqual(3_900_000, $slept);
		self::assertLessThanOrEqual(4_100_000, $slept);
	}

	public function testUnlimitedThrottleNeverSleeps(): void {
		$throttle = new Throttle(0, null, function (): void {
			self::fail('must not sleep');
		});
		$throttle->consume(PHP_INT_MAX);
		self::assertTrue($throttle->isUnlimited());
	}

	public function testHashingReaderHashesExactlyWhatWasRead(): void {
		$data = random_bytes(123_457);
		$handle = self::memory($data);
		$reader = new HashingReader($handle, strlen($data));
		$out = '';
		while (($chunk = $reader->read(10_000)) !== '') {
			$out .= $chunk;
		}
		$result = $reader->finish();
		self::assertSame($data, $out);
		self::assertSame(hash('sha256', $data), $result['sha256']);
		self::assertSame(md5($data), $result['md5']);
		self::assertSame(strlen($data), $result['size']);
	}

	public function testShrunkFileIsDetected(): void {
		$reader = new HashingReader(self::memory(random_bytes(1000)), 2000);
		$this->expectException(SourceChangedException::class);
		while ($reader->read(4096) !== '') {
		}
	}

	public function testGrownFileIsDetected(): void {
		$reader = new HashingReader(self::memory(random_bytes(3000)), 2000);
		$this->expectException(SourceChangedException::class);
		while ($reader->read(4096) !== '') {
		}
	}

	public function testCopyTo(): void {
		$data = random_bytes(3_000_000);
		$reader = new HashingReader(self::memory($data), strlen($data));
		$target = fopen('php://temp', 'w+b');
		$reader->copyTo($target, 65536);
		$result = $reader->finish();
		rewind($target);
		self::assertSame($data, stream_get_contents($target));
		self::assertSame(hash('sha256', $data), $result['sha256']);
	}

	/**
	 * @return resource
	 */
	private static function memory(string $data) {
		$handle = fopen('php://temp', 'w+b');
		fwrite($handle, $data);
		rewind($handle);
		return $handle;
	}
}

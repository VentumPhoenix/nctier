<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Service;

use OCA\NcTier\Service\TimeWindow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimeWindowTest extends TestCase {
	/**
	 * @return array<string, array{string, string, string, string, bool}>
	 */
	public static function moments(): array {
		return [
			// local time, zone, window start, window end, inside?
			'inside a night window' => ['2026-11-28 03:00', 'UTC', '01:00', '07:00', true],
			'at its start' => ['2026-11-28 01:00', 'UTC', '01:00', '07:00', true],
			'at its end (excluded)' => ['2026-11-28 07:00', 'UTC', '01:00', '07:00', false],
			'before it' => ['2026-11-28 00:59', 'UTC', '01:00', '07:00', false],
			'over midnight, late' => ['2026-11-28 23:30', 'UTC', '22:00', '06:00', true],
			'over midnight, early' => ['2026-11-29 05:59', 'UTC', '22:00', '06:00', true],
			'over midnight, outside' => ['2026-11-28 12:00', 'UTC', '22:00', '06:00', false],
			'in the configured zone' => ['2026-11-28 03:00', 'Europe/Berlin', '01:00', '07:00', true],
			'summer time in the configured zone' => ['2026-07-01 06:30', 'Europe/Berlin', '01:00', '07:00', true],
			'empty means always' => ['2026-11-28 12:00', 'UTC', '', '', true],
			'zero length means always' => ['2026-11-28 12:00', 'UTC', '03:00', '03:00', true],
		];
	}

	#[DataProvider('moments')]
	public function testContains(string $local, string $zone, string $start, string $end, bool $inside): void {
		$timestamp = (new \DateTimeImmutable($local, new \DateTimeZone($zone)))->getTimestamp();
		self::assertSame($inside, TimeWindow::contains($timestamp, $zone, $start, $end));
	}

	public function testTheWindowIsReadInTheConfiguredZoneNotInUtc(): void {
		// 03:00 in Berlin (winter) is 02:00 UTC: inside 02:30-04:00 Berlin
		// time only if the zone is honoured.
		$timestamp = (new \DateTimeImmutable('2026-11-28 03:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
		self::assertTrue(TimeWindow::contains($timestamp, 'Europe/Berlin', '02:30', '04:00'));
		self::assertFalse(TimeWindow::contains($timestamp, 'UTC', '02:30', '04:00'));
	}

	public function testAnUnknownZoneCountsAsUtc(): void {
		$timestamp = (new \DateTimeImmutable('2026-11-28 03:00', new \DateTimeZone('UTC')))->getTimestamp();
		self::assertTrue(TimeWindow::contains($timestamp, 'Not/AZone', '02:00', '04:00'));
	}
}

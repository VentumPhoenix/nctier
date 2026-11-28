<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

/**
 * The daily time window in which tiering runs (design §8.4).
 */
final class TimeWindow {
	/**
	 * Is $timestamp inside the window that starts at $start and ends before
	 * $end, both "HH:MM" in $timezone? A window that ends before it starts
	 * runs over midnight. An empty or zero-length window means always. An
	 * unknown time zone counts as UTC.
	 */
	public static function contains(int $timestamp, string $timezone, string $start, string $end): bool {
		if ($start === '' || $end === '' || $start === $end) {
			return true;
		}
		try {
			$zone = new \DateTimeZone($timezone);
		} catch (\Exception) {
			$zone = new \DateTimeZone('UTC');
		}
		$now = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->format('H:i');
		return $start < $end ? ($now >= $start && $now < $end) : ($now >= $start || $now < $end);
	}
}

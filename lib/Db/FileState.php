<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Db;

/**
 * Tiering state of a local file. HOT files have no index row at all.
 */
final class FileState {
	/** Full content locally and an identical, verified remote copy. */
	public const CACHED = 1;
	/** The local file is a placeholder. */
	public const COLD = 2;

	public static function name(int $state): string {
		return match ($state) {
			self::CACHED => 'cached',
			self::COLD => 'cold',
			default => 'unknown(' . $state . ')',
		};
	}
}

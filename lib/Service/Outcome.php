<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

/**
 * Result of one per-file operation (upload, eviction, recall).
 */
final class Outcome {
	public const DONE = 'done';
	/** Nothing to do, or not eligible (not an error). */
	public const SKIPPED = 'skipped';
	/** In use right now; try again later. */
	public const BUSY = 'busy';
	public const FAILED = 'failed';

	private function __construct(
		public readonly string $status,
		public readonly string $reason,
		public readonly int $bytes,
	) {
	}

	public static function done(int $bytes = 0, string $reason = ''): self {
		return new self(self::DONE, $reason, $bytes);
	}

	public static function skipped(string $reason): self {
		return new self(self::SKIPPED, $reason, 0);
	}

	public static function busy(string $reason): self {
		return new self(self::BUSY, $reason, 0);
	}

	public static function failed(string $reason): self {
		return new self(self::FAILED, $reason, 0);
	}

	public function isDone(): bool {
		return $this->status === self::DONE;
	}

	public function __toString(): string {
		return $this->status . ($this->reason === '' ? '' : ': ' . $this->reason);
	}
}

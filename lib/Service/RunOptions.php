<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

final class RunOptions {
	/**
	 * @param bool $force run even if the mode is not "active" or outside the time window
	 * @param null|\Closure(string): void $progress
	 */
	public function __construct(
		public readonly bool $dryRun = false,
		public readonly bool $force = false,
		public readonly ?string $user = null,
		public readonly ?int $maxFiles = null,
		public readonly ?int $maxBytes = null,
		public readonly ?\Closure $progress = null,
	) {
	}

	public function say(string $line): void {
		if ($this->progress !== null) {
			($this->progress)($line);
		}
	}
}

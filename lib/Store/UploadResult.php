<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store;

final class UploadResult {
	public function __construct(
		public readonly int $size,
		/** SHA-256 of the bytes sent, confirmed against the remote copy. */
		public readonly string $sha256,
		public readonly string $md5,
		public readonly string $verification,
	) {
	}
}

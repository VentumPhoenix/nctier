<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store;

final class StoreCapabilities {
	public function __construct(
		/** The store can compute a SHA-256 of an object without downloading it. */
		public readonly bool $remoteHash,
		/** How upload() proves the remote copy correct, for display. */
		public readonly string $verificationMethod,
	) {
	}
}

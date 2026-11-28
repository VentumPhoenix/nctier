<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store;

final class ObjectStat {
	public function __construct(
		public readonly string $key,
		public readonly int $size,
		/** MD5 or S3 ETag if the store reports one cheaply. */
		public readonly ?string $etag = null,
	) {
	}
}

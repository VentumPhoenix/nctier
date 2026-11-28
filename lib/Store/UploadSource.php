<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store;

use OCA\NcTier\Stream\Throttle;

/**
 * A local file to upload. The store reads exactly $size bytes from $path.
 */
final class UploadSource {
	/**
	 * @param array<string, string|int> $metadata informational (origin path, user,
	 *                                            mtime, MIME type); stored next to the object
	 *                                            for disaster recovery, never trusted
	 */
	public function __construct(
		public readonly string $path,
		public readonly int $size,
		public readonly array $metadata = [],
		public readonly ?Throttle $throttle = null,
	) {
	}
}

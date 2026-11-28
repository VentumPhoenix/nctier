<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Placeholder\Placeholder;

/**
 * A placeholder found on disk in a user's home directory.
 */
final class ColdFile {
	public function __construct(
		public readonly string $uid,
		/** Path inside the home storage, e.g. "files_trashbin/files/a.jpg.d1700000000" */
		public readonly string $path,
		public readonly string $physicalPath,
		public readonly Placeholder $placeholder,
	) {
	}
}

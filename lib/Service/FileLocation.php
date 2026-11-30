<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Storage\TieringWrapper;

/**
 * Where the bytes of a file are: in a home folder, or in another storage of
 * the server's own file system (a group folder, an external storage of
 * type Local).
 */
final class FileLocation {
	public function __construct(
		public readonly TieringWrapper $wrapper,
		/** Path inside the wrapper's storage */
		public readonly string $path,
		public readonly int $storageId,
		public readonly bool $inHome,
		/** For messages: the Nextcloud path of a home file, else the path on disk */
		public readonly string $name,
	) {
	}

	public function physicalPath(): string {
		return $this->wrapper->physicalPath($this->path);
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Placeholder\Placeholder;

/**
 * A placeholder found on disk: in a user's home directory, or in another
 * storage of the server's own file system (group folders, external storages
 * of type Local).
 */
final class ColdFile {
	public function __construct(
		/** The user whose home holds it; '' when it is in another storage */
		public readonly string $uid,
		/** Path inside its storage, e.g. "files_trashbin/files/a.jpg.d1700000000" */
		public readonly string $path,
		public readonly string $physicalPath,
		public readonly Placeholder $placeholder,
		/** The root directory of the other storage it is in, or null for a home */
		public readonly ?string $storageRoot = null,
	) {
	}

	/**
	 * Where it is, for messages.
	 */
	public function location(): string {
		return $this->storageRoot === null ? $this->uid . '/' . $this->path : rtrim($this->storageRoot, '/') . '/' . $this->path;
	}
}

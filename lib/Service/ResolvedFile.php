<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Storage\TieringWrapper;
use OCP\Files\File;

final class ResolvedFile {
	public function __construct(
		public readonly string $owner,
		public readonly File $node,
		public readonly TieringWrapper $wrapper,
		public readonly string $internalPath,
		public readonly int $storageId,
	) {
	}

	public function physicalPath(): string {
		return $this->wrapper->physicalPath($this->internalPath);
	}
}

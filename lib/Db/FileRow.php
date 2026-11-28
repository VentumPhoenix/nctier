<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Db;

final class FileRow {
	public function __construct(
		public readonly int $fileId,
		public readonly int $objectId,
		public readonly int $state,
		public readonly int $storageId,
		public readonly int $localSize,
		public readonly int $localMtime,
		public readonly int $localInode,
		public readonly ?int $cachedAt,
		public readonly int $updatedAt,
	) {
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function fromRow(array $row): self {
		return new self(
			(int)$row['fileid'],
			(int)$row['object_id'],
			(int)$row['state'],
			(int)$row['storage_id'],
			(int)$row['local_size'],
			(int)$row['local_mtime'],
			(int)$row['local_inode'],
			$row['cached_at'] === null ? null : (int)$row['cached_at'],
			(int)$row['updated_at'],
		);
	}
}

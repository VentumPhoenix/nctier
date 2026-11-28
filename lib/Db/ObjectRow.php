<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Db;

final class ObjectRow {
	public function __construct(
		public readonly int $id,
		public readonly string $storeId,
		public readonly string $objectKey,
		public readonly int $size,
		public readonly string $sha256,
		public readonly string $md5,
		public readonly int $state,
		public readonly int $createdAt,
		public readonly ?int $verifiedAt,
		public readonly int $lastRefAt,
		public readonly int $lastSeenSweep,
		public readonly ?int $unreferencedSince,
		public readonly ?int $unreferencedSweep,
		public readonly ?string $trashDay,
		public readonly ?int $trashedAt,
		public readonly bool $needsRestore,
		public readonly ?int $originFileId,
	) {
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function fromRow(array $row): self {
		$nullableInt = static fn (mixed $v): ?int => $v === null ? null : (int)$v;
		return new self(
			(int)$row['id'],
			(string)$row['store_id'],
			(string)$row['object_key'],
			(int)$row['size'],
			(string)$row['sha256'],
			(string)$row['md5'],
			(int)$row['state'],
			(int)$row['created_at'],
			$nullableInt($row['verified_at']),
			(int)$row['last_ref_at'],
			(int)$row['last_seen_sweep'],
			$nullableInt($row['unreferenced_since']),
			$nullableInt($row['unreferenced_sweep'] ?? null),
			$row['trash_day'] === null ? null : (string)$row['trash_day'],
			$nullableInt($row['trashed_at']),
			(int)$row['needs_restore'] === 1,
			$nullableInt($row['origin_fileid']),
		);
	}
}

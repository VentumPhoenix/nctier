<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Db;

final class RunRow {
	/**
	 * @param array<string, mixed> $stats
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $kind,
		public readonly string $status,
		public readonly int $startedAt,
		public readonly ?int $finishedAt,
		public readonly string $nonce,
		public readonly array $stats,
		public readonly ?string $error,
	) {
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function fromRow(array $row): self {
		$stats = $row['stats'] === null ? [] : json_decode((string)$row['stats'], true);
		return new self(
			(int)$row['id'],
			(string)$row['kind'],
			(string)$row['status'],
			(int)$row['started_at'],
			$row['finished_at'] === null ? null : (int)$row['finished_at'],
			(string)$row['nonce'],
			is_array($stats) ? $stats : [],
			$row['error'] === null ? null : (string)$row['error'],
		);
	}
}

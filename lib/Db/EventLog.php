<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Append-only trail of state transitions (table nctier_log). Used for support
 * and for reconstructing what happened to a file.
 */
class EventLog {
	private const TABLE = 'nctier_log';

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * @param array<string, mixed> $details
	 */
	public function add(string $action, ?int $fileId, ?int $objectId, array $details, int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)->values([
			'ts' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'fileid' => $qb->createNamedParameter($fileId, $fileId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'object_id' => $qb->createNamedParameter($objectId, $objectId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'action' => $qb->createNamedParameter(substr($action, 0, 32)),
			'details' => $qb->createNamedParameter($details === [] ? null : json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)),
		])->executeStatement();
	}

	/**
	 * @return list<array{ts: int, action: string, object_id: ?int, details: ?string}>
	 */
	public function forFile(int $fileId, int $limit = 50): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('ts', 'action', 'object_id', 'details')->from(self::TABLE)
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = [
				'ts' => (int)$row['ts'],
				'action' => (string)$row['action'],
				'object_id' => $row['object_id'] === null ? null : (int)$row['object_id'],
				'details' => $row['details'] === null ? null : (string)$row['details'],
			];
		}
		$result->closeCursor();
		return $rows;
	}

	public function prune(int $before): int {
		$qb = $this->db->getQueryBuilder();
		return $qb->delete(self::TABLE)
			->where($qb->expr()->lt('ts', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}

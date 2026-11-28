<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Db;

use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Last user-facing read per file (table nctier_access, design §8.1).
 */
class AccessRepository {
	private const TABLE = 'nctier_access';

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function record(int $fileId, int $now): void {
		$qb = $this->db->getQueryBuilder();
		$updated = $qb->update(self::TABLE)
			->set('last_access', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		if ($updated > 0) {
			return;
		}
		$insert = $this->db->getQueryBuilder();
		try {
			$insert->insert(self::TABLE)->values([
				'fileid' => $insert->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'last_access' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (DbException $e) {
			// A concurrent request recorded it first, or the value was unchanged.
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}
	}

	public function lastAccess(int $fileId): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('last_access')->from(self::TABLE)
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();
		return $value === false ? null : (int)$value;
	}

	public function delete(int $fileId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}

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

	/**
	 * Forget the reads of files that no longer exist: at most $limit per
	 * call, the rest the next day.
	 *
	 * @return int the rows deleted
	 */
	public function deleteOrphans(int $limit = 50_000): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('a.fileid')->from(self::TABLE, 'a')
			->leftJoin('a', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'a.fileid'))
			->where($qb->expr()->isNull('f.fileid'))
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$orphans = [];
		while (($id = $result->fetchOne()) !== false) {
			$orphans[] = (int)$id;
		}
		$result->closeCursor();
		foreach (array_chunk($orphans, 500) as $chunk) {
			$delete = $this->db->getQueryBuilder();
			$delete->delete(self::TABLE)
				->where($delete->expr()->in('fileid', $delete->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		return count($orphans);
	}
}

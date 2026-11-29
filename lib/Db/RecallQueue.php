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
 * Files waiting to be brought back to local disk (table nctier_queue).
 */
class RecallQueue {
	private const TABLE = 'nctier_queue';

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function request(int $fileId, int $now): void {
		$this->db->insertIgnoreConflict(self::TABLE, [
			'fileid' => $fileId,
			'requested_at' => $now,
			'attempts' => 0,
			'next_attempt_at' => 0,
		]);
	}

	/**
	 * @return list<int> file ids that are due
	 */
	public function due(int $now, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('fileid')->from(self::TABLE)
			->where($qb->expr()->lte('next_attempt_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->orderBy('requested_at', 'ASC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$ids = [];
		while (($id = $result->fetchOne()) !== false) {
			$ids[] = (int)$id;
		}
		$result->closeCursor();
		return $ids;
	}

	public function remove(int $fileId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function defer(int $fileId, string $error, int $nextAttemptAt): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('attempts', $qb->func()->add('attempts', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->set('next_attempt_at', $qb->createNamedParameter($nextAttemptAt, IQueryBuilder::PARAM_INT))
			->set('last_error', $qb->createNamedParameter(mb_substr($error, 0, 250)))
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function isQueued(int $fileId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('fileid')->from(self::TABLE)
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	public function attempts(int $fileId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('attempts')->from(self::TABLE)
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();
		return $value === false ? 0 : (int)$value;
	}

	public function count(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('fileid'))->from(self::TABLE);
		$result = $qb->executeQuery();
		$n = (int)$result->fetchOne();
		$result->closeCursor();
		return $n;
	}
}

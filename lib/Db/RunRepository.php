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
 * Job runs and sweeps (table nctier_runs).
 */
class RunRepository {
	private const TABLE = 'nctier_runs';

	public const STATUS_RUNNING = 'running';
	public const STATUS_COMPLETE = 'complete';
	public const STATUS_INCOMPLETE = 'incomplete';
	public const STATUS_FAILED = 'failed';

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function start(string $kind, string $nonce, int $now): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)->values([
			'kind' => $qb->createNamedParameter($kind),
			'status' => $qb->createNamedParameter(self::STATUS_RUNNING),
			'started_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'nonce' => $qb->createNamedParameter($nonce),
		])->executeStatement();
		return $qb->getLastInsertId();
	}

	/**
	 * @param array<string, mixed> $stats
	 */
	public function finish(int $id, string $status, array $stats, ?string $error, int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('status', $qb->createNamedParameter($status))
			->set('finished_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('stats', $qb->createNamedParameter(json_encode($stats, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)))
			->set('error', $qb->createNamedParameter($error === null ? null : mb_substr($error, 0, 4000)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function last(string $kind, ?string $status = null): ?RunRow {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('kind', $qb->createNamedParameter($kind)));
		if ($status !== null) {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		$qb->orderBy('id', 'DESC')->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : RunRow::fromRow($row);
	}

	public function prune(int $before): int {
		$qb = $this->db->getQueryBuilder();
		return $qb->delete(self::TABLE)
			->where($qb->expr()->lt('started_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter(self::STATUS_RUNNING)))
			->executeStatement();
	}
}

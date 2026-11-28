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
 * Database leases for mutual exclusion of background work. Independent of
 * Nextcloud's file locking configuration, so it also works where file locking
 * is disabled.
 */
class LeaseRepository {
	private const TABLE = 'nctier_leases';

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function acquire(string $name, string $owner, int $ttl, int $now): bool {
		$qb = $this->db->getQueryBuilder();
		$taken = $qb->update(self::TABLE)
			->set('owner', $qb->createNamedParameter($owner))
			->set('expires_at', $qb->createNamedParameter($now + $ttl, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->lt('expires_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('owner', $qb->createNamedParameter($owner)),
			))
			->executeStatement();
		if ($taken > 0) {
			return true;
		}
		$insert = $this->db->getQueryBuilder();
		try {
			$insert->insert(self::TABLE)->values([
				'name' => $insert->createNamedParameter($name),
				'owner' => $insert->createNamedParameter($owner),
				'expires_at' => $insert->createNamedParameter($now + $ttl, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			return true;
		} catch (DbException $e) {
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return false;
			}
			throw $e;
		}
	}

	public function renew(string $name, string $owner, int $ttl, int $now): bool {
		$qb = $this->db->getQueryBuilder();
		return $qb->update(self::TABLE)
			->set('expires_at', $qb->createNamedParameter($now + $ttl, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
			->andWhere($qb->expr()->eq('owner', $qb->createNamedParameter($owner)))
			->executeStatement() > 0;
	}

	public function release(string $name, string $owner): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
			->andWhere($qb->expr()->eq('owner', $qb->createNamedParameter($owner)))
			->executeStatement();
	}
}

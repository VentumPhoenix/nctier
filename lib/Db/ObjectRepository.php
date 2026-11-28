<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Db;

use OCA\NcTier\Placeholder\Placeholder;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Remote objects (table nctier_objects).
 *
 * State changes that garbage collection depends on are conditional updates:
 * they only happen if the row is still in the expected state, so concurrent
 * processes cannot interleave a reference and a deletion (design §9.3).
 */
class ObjectRepository {
	private const TABLE = 'nctier_objects';

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function createUploading(string $storeId, string $key, int $size, ?int $originFileId, int $now): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)->values([
			'store_id' => $qb->createNamedParameter($storeId),
			'object_key' => $qb->createNamedParameter($key),
			'size' => $qb->createNamedParameter($size, IQueryBuilder::PARAM_INT),
			'state' => $qb->createNamedParameter(ObjectState::UPLOADING, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'last_ref_at' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			'origin_fileid' => $qb->createNamedParameter($originFileId, $originFileId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return $qb->getLastInsertId();
	}

	/**
	 * uploading → present, after successful remote verification.
	 */
	public function markPresent(int $id, string $sha256, string $md5, int $now): void {
		$qb = $this->db->getQueryBuilder();
		$changed = $qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT))
			->set('sha256', $qb->createNamedParameter($sha256))
			->set('md5', $qb->createNamedParameter($md5))
			->set('verified_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('last_ref_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::UPLOADING, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		if ($changed !== 1) {
			throw new \RuntimeException('Object ' . $id . ' was not in state uploading');
		}
	}

	/**
	 * uploading → deleted, for uploads that failed and were cleaned up.
	 */
	public function markUploadDiscarded(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::DELETED, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::UPLOADING, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function markVerified(int $id, int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('verified_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function markMissing(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::MISSING, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function find(int $id): ?ObjectRow {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->one($qb);
	}

	public function findByKey(string $storeId, string $key): ?ObjectRow {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)))
			->andWhere($qb->expr()->eq('object_key', $qb->createNamedParameter($key)));
		return $this->one($qb);
	}

	/**
	 * Record that a placeholder referencing this object was just created or
	 * found. Bumps last_ref_at for present objects; flags objects that garbage
	 * collection already moved towards the trash so they get restored.
	 * Creates the row if it does not exist (database restored from backup).
	 */
	public function touchReference(Placeholder $placeholder, int $now): ObjectRow {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('last_ref_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('unreferenced_since', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('store_id', $qb->createNamedParameter($placeholder->storeId)))
			->andWhere($qb->expr()->eq('object_key', $qb->createNamedParameter($placeholder->objectKey)))
			->executeStatement();

		$row = $this->findByKey($placeholder->storeId, $placeholder->objectKey);
		if ($row === null) {
			return $this->insertFromPlaceholder($placeholder, $now);
		}
		if (in_array($row->state, [ObjectState::TRASHING, ObjectState::TRASHED, ObjectState::DELETED, ObjectState::MISSING], true) && !$row->needsRestore) {
			$this->flagNeedsRestore($row->id);
			$row = $this->find($row->id) ?? $row;
		}
		return $row;
	}

	public function flagNeedsRestore(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('needs_restore', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function insertFromPlaceholder(Placeholder $placeholder, int $now): ObjectRow {
		$qb = $this->db->getQueryBuilder();
		try {
			$qb->insert(self::TABLE)->values([
				'store_id' => $qb->createNamedParameter($placeholder->storeId),
				'object_key' => $qb->createNamedParameter($placeholder->objectKey),
				'size' => $qb->createNamedParameter($placeholder->size, IQueryBuilder::PARAM_INT),
				'sha256' => $qb->createNamedParameter($placeholder->sha256),
				'md5' => $qb->createNamedParameter($placeholder->md5),
				'state' => $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT),
				'created_at' => $qb->createNamedParameter($placeholder->created, IQueryBuilder::PARAM_INT),
				'last_ref_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}
		$row = $this->findByKey($placeholder->storeId, $placeholder->objectKey);
		if ($row === null) {
			throw new \RuntimeException('Object row vanished after insert');
		}
		return $row;
	}

	/**
	 * @return list<ObjectRow>
	 */
	public function findByState(int $state, int $limit, int $afterId = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('state', $qb->createNamedParameter($state, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->many($qb);
	}

	/**
	 * @return array<string, array{count: int, bytes: int}> keyed by state name
	 */
	public function statistics(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('state')
			->selectAlias($qb->func()->count('id'), 'n')
			->selectAlias($qb->func()->sum('size'), 'bytes')
			->from(self::TABLE)
			->groupBy('state');
		$result = $qb->executeQuery();
		$stats = [];
		while ($row = $result->fetch()) {
			$stats[ObjectState::name((int)$row['state'])] = ['count' => (int)$row['n'], 'bytes' => (int)$row['bytes']];
		}
		$result->closeCursor();
		return $stats;
	}

	private function one(IQueryBuilder $qb): ?ObjectRow {
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : ObjectRow::fromRow($row);
	}

	/**
	 * @return list<ObjectRow>
	 */
	private function many(IQueryBuilder $qb): array {
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = ObjectRow::fromRow($row);
		}
		$result->closeCursor();
		return $rows;
	}
}

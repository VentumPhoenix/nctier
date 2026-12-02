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

	/**
	 * Present objects, those whose content was checked longest ago first.
	 *
	 * @return list<ObjectRow>
	 */
	public function findLeastRecentlyVerified(string $storeId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT)))
			// Never checked first, whichever way the database sorts NULL.
			->orderBy($qb->createFunction('COALESCE(' . $qb->getColumnName('verified_at') . ', 0)'), 'ASC')
			->addOrderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->many($qb);
	}

	/**
	 * present → missing.
	 *
	 * @return bool false if the object was no longer present
	 */
	public function markMissing(int $id): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::MISSING, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() > 0;
	}

	/** missing → present, when an audit finds the object again. */
	public function markFoundAgain(int $id, int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT))
			// It was verified just now: the content checks come to it last.
			->set('verified_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::MISSING, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * missing → deleted, for an object that is lost for good and that nothing
	 * refers to any more: complete sweep $sweepId did not see a placeholder
	 * for it, and no reference was created since that sweep started.
	 */
	public function forgetLost(int $id, int $sweepId, int $sweepStartedAt): bool {
		$qb = $this->db->getQueryBuilder();
		return $qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::DELETED, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::MISSING, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('last_seen_sweep', $qb->createNamedParameter($sweepId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('last_ref_at', $qb->createNamedParameter($sweepStartedAt, IQueryBuilder::PARAM_INT)))
			->executeStatement() === 1;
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
			->set('unreferenced_sweep', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('store_id', $qb->createNamedParameter($placeholder->storeId)))
			->andWhere($qb->expr()->eq('object_key', $qb->createNamedParameter($placeholder->objectKey)))
			->executeStatement();

		$row = $this->findByKey($placeholder->storeId, $placeholder->objectKey);
		if ($row === null) {
			return $this->insertFromPlaceholder($placeholder, $now);
		}
		// Garbage collection moved this object towards deletion although a
		// placeholder still uses it: have it restored (design §9.4).
		if (in_array($row->state, [ObjectState::TRASHING, ObjectState::TRASHED, ObjectState::DELETED], true) && !$row->needsRestore) {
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
	 * @param ?string $storeId the objects of this store only; null: of every
	 *        store this instance ever used
	 * @return array<string, array{count: int, bytes: int}> keyed by state name
	 */
	public function statistics(?string $storeId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('state')
			->selectAlias($qb->func()->count('id'), 'n')
			->selectAlias($qb->func()->sum('size'), 'bytes')
			->from(self::TABLE)
			->groupBy('state');
		if ($storeId !== null) {
			$qb->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)));
		}
		$result = $qb->executeQuery();
		$stats = [];
		while ($row = $result->fetch()) {
			$stats[ObjectState::name((int)$row['state'])] = ['count' => (int)$row['n'], 'bytes' => (int)$row['bytes']];
		}
		$result->closeCursor();
		return $stats;
	}

	// ------------------------------------------------------------------
	// Sweep and garbage collection (design §9). Every transition that can
	// lead towards deletion is a conditional update.
	// ------------------------------------------------------------------

	/**
	 * Record that a sweep found placeholders for these objects. Missing rows
	 * are created (database restored from an older backup); objects that
	 * garbage collection is deleting are flagged for restoration.
	 *
	 * @param list<Placeholder> $placeholders
	 */
	public function markSeen(array $placeholders, int $sweepId, int $now): void {
		$byKey = [];
		foreach ($placeholders as $placeholder) {
			$byKey[$placeholder->storeId][$placeholder->objectKey] = $placeholder;
		}
		foreach ($byKey as $storeId => $group) {
			foreach (array_chunk(array_keys($group), 500) as $keys) {
				$qb = $this->db->getQueryBuilder();
				$qb->update(self::TABLE)
					->set('last_seen_sweep', $qb->createNamedParameter($sweepId, IQueryBuilder::PARAM_INT))
					->set('unreferenced_since', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
					->set('unreferenced_sweep', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
					->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)))
					->andWhere($qb->expr()->in('object_key', $qb->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)))
					->executeStatement();

				$select = $this->db->getQueryBuilder();
				$select->select('object_key', 'state')->from(self::TABLE)
					->where($select->expr()->eq('store_id', $select->createNamedParameter($storeId)))
					->andWhere($select->expr()->in('object_key', $select->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)));
				$result = $select->executeQuery();
				$known = [];
				while ($row = $result->fetch()) {
					$known[(string)$row['object_key']] = (int)$row['state'];
				}
				$result->closeCursor();

				foreach ($keys as $key) {
					$state = $known[$key] ?? null;
					if ($state === null || in_array($state, [ObjectState::TRASHING, ObjectState::TRASHED, ObjectState::DELETED], true)) {
						// touchReference() inserts missing rows and flags deletions in progress.
						$row = $this->touchReference($group[$key], $now);
						$this->setLastSeen($row->id, $sweepId);
					}
				}
			}
		}
	}

	private function setLastSeen(int $id, int $sweepId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('last_seen_sweep', $qb->createNamedParameter($sweepId, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * Present objects of a store that the given sweep did not see.
	 *
	 * @return list<ObjectRow>
	 */
	public function findPresentUnseen(string $storeId, int $sweepId, int $afterId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('last_seen_sweep', $qb->createNamedParameter($sweepId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->many($qb);
	}

	public function markUnreferenced(int $id, int $sweepId, int $sweepStartedAt): bool {
		$qb = $this->db->getQueryBuilder();
		return $qb->update(self::TABLE)
			->set('unreferenced_since', $qb->createNamedParameter($sweepStartedAt, IQueryBuilder::PARAM_INT))
			->set('unreferenced_sweep', $qb->createNamedParameter($sweepId, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('unreferenced_sweep'))
			->andWhere($qb->expr()->lt('last_seen_sweep', $qb->createNamedParameter($sweepId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('last_ref_at', $qb->createNamedParameter($sweepStartedAt, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('needs_restore', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->executeStatement() === 1;
	}

	/**
	 * Objects that may be trashed after complete sweep $sweepId (pre-filter;
	 * the caller re-checks every row with GcPolicy).
	 *
	 * @return list<ObjectRow>
	 */
	public function findTrashCandidates(string $storeId, int $sweepId, int $unreferencedBefore, int $afterId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('unreferenced_sweep'))
			->andWhere($qb->expr()->lt('unreferenced_sweep', $qb->createNamedParameter($sweepId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('unreferenced_since', $qb->createNamedParameter($unreferencedBefore, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->many($qb);
	}

	/**
	 * present → trashing, only if every deletion condition still holds in the
	 * database at this instant. The day of the remote trash it goes to is
	 * recorded now, so that a collection that stops before finishTrashing()
	 * leaves the object where the next one can find it.
	 */
	public function beginTrashing(ObjectRow $object, int $sweepId, int $unreferencedBefore, string $day): bool {
		$qb = $this->db->getQueryBuilder();
		return $qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::TRASHING, IQueryBuilder::PARAM_INT))
			->set('trash_day', $qb->createNamedParameter($day))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($object->id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('needs_restore', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('last_seen_sweep', $qb->createNamedParameter($sweepId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('unreferenced_sweep', $qb->createNamedParameter($sweepId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('unreferenced_since', $qb->createNamedParameter($unreferencedBefore, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('last_ref_at', $qb->createNamedParameter((int)$object->unreferencedSince, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('unreferenced_since', $qb->createNamedParameter((int)$object->unreferencedSince, IQueryBuilder::PARAM_INT)))
			->executeStatement() === 1;
	}

	public function finishTrashing(int $id, string $day, int $now): bool {
		$qb = $this->db->getQueryBuilder();
		return $qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::TRASHED, IQueryBuilder::PARAM_INT))
			->set('trash_day', $qb->createNamedParameter($day))
			->set('trashed_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::TRASHING, IQueryBuilder::PARAM_INT)))
			->executeStatement() === 1;
	}

	public function abortTrashing(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT))
			->set('trash_day', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::TRASHING, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** Back to present after a restore from the remote trash. */
	public function markRestored(int $id, int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT))
			->set('needs_restore', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('trash_day', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('trashed_at', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('unreferenced_since', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('unreferenced_sweep', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('last_ref_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * trashed → deleted, unless a placeholder turned up in the meantime.
	 */
	public function markPurged(int $id): bool {
		$qb = $this->db->getQueryBuilder();
		return $qb->update(self::TABLE)
			->set('state', $qb->createNamedParameter(ObjectState::DELETED, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::TRASHED, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('needs_restore', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->executeStatement() === 1;
	}

	/**
	 * @return list<ObjectRow>
	 */
	public function findNeedingRestore(string $storeId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)))
			->andWhere($qb->expr()->eq('needs_restore', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->many($qb);
	}

	/**
	 * @return list<ObjectRow>
	 */
	public function findTrashedBefore(string $storeId, int $trashedBefore, int $afterId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::TRASHED, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('trashed_at', $qb->createNamedParameter($trashedBefore, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->many($qb);
	}

	/**
	 * Uploads that never became present (crashed or abandoned).
	 *
	 * @return list<ObjectRow>
	 */
	public function findStaleUploads(string $storeId, int $createdBefore, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(ObjectState::UPLOADING, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('created_at', $qb->createNamedParameter($createdBefore, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->many($qb);
	}

	public function countInState(string $storeId, int $state): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from(self::TABLE)
			->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter($state, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$n = (int)$result->fetchOne();
		$result->closeCursor();
		return $n;
	}

	/**
	 * @return \Generator<int, ObjectRow>
	 */
	public function iterateStore(string $storeId, int $state): \Generator {
		$after = 0;
		do {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from(self::TABLE)
				->where($qb->expr()->eq('store_id', $qb->createNamedParameter($storeId)))
				->andWhere($qb->expr()->eq('state', $qb->createNamedParameter($state, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
				->orderBy('id', 'ASC')
				->setMaxResults(1000);
			$rows = $this->many($qb);
			foreach ($rows as $row) {
				$after = $row->id;
				yield $row;
			}
		} while (count($rows) === 1000);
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

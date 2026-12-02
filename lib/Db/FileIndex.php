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
 * Index of local files with a tiering state (table nctier_files).
 *
 * This is an index, not the truth: placeholders carry their own identity and
 * the sweep rebuilds this table from them (design §2, P3).
 */
class FileIndex {
	private const TABLE = 'nctier_files';

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function get(int $fileId): ?FileRow {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : FileRow::fromRow($row);
	}

	public function put(int $fileId, int $objectId, int $state, int $storageId, int $size, int $mtime, int $inode, ?int $cachedAt, int $now): void {
		$values = [
			'object_id' => [$objectId, IQueryBuilder::PARAM_INT],
			'state' => [$state, IQueryBuilder::PARAM_INT],
			'storage_id' => [$storageId, IQueryBuilder::PARAM_INT],
			'local_size' => [$size, IQueryBuilder::PARAM_INT],
			'local_mtime' => [$mtime, IQueryBuilder::PARAM_INT],
			'local_inode' => [$inode, IQueryBuilder::PARAM_INT],
			'cached_at' => [$cachedAt, $cachedAt === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT],
			'updated_at' => [$now, IQueryBuilder::PARAM_INT],
		];

		// Update, else insert; if another process inserted the row in
		// between, update after all. No transaction, and no error when two
		// processes index the same file at once: the later write wins.
		if ($this->update($fileId, $values) > 0) {
			return;
		}
		$row = ['fileid' => $fileId];
		foreach ($values as $column => [$value]) {
			$row[$column] = $value;
		}
		if ($this->db->insertIgnoreConflict(self::TABLE, $row) > 0) {
			return;
		}
		$this->update($fileId, $values);
	}

	/**
	 * Nextcloud counts matched rows on every database (CLIENT_FOUND_ROWS on
	 * MySQL), so an update with unchanged values counts too.
	 *
	 * @param array<string, array{0: int|null, 1: int}> $values
	 * @return int the rows matched
	 */
	private function update(int $fileId, array $values): int {
		$update = $this->db->getQueryBuilder();
		$update->update(self::TABLE);
		foreach ($values as $column => [$value, $type]) {
			$update->set($column, $update->createNamedParameter($value, $type));
		}
		return $update->where($update->expr()->eq('fileid', $update->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function delete(int $fileId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * Delete the row only if it still points at the given object and state.
	 */
	public function deleteIf(int $fileId, int $objectId, int $state): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('object_id', $qb->createNamedParameter($objectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter($state, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * CACHED rows whose object was verified before $settledBefore, oldest first.
	 *
	 * @return list<FileRow>
	 */
	public function findSettledCached(int $settledBefore, int $limit, int $afterFileId = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.*')->from(self::TABLE, 'f')
			->innerJoin('f', 'nctier_objects', 'o', $qb->expr()->eq('o.id', 'f.object_id'))
			->where($qb->expr()->eq('f.state', $qb->createNamedParameter(FileState::CACHED, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('o.state', $qb->createNamedParameter(ObjectState::PRESENT, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('o.verified_at', $qb->createNamedParameter($settledBefore, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('f.fileid', $qb->createNamedParameter($afterFileId, IQueryBuilder::PARAM_INT)))
			->orderBy('f.fileid', 'ASC')
			->setMaxResults($limit);
		return $this->many($qb);
	}

	/**
	 * @return list<FileRow>
	 */
	public function findByState(int $state, int $limit, int $afterFileId = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('state', $qb->createNamedParameter($state, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('fileid', $qb->createNamedParameter($afterFileId, IQueryBuilder::PARAM_INT)))
			->orderBy('fileid', 'ASC')
			->setMaxResults($limit);
		return $this->many($qb);
	}

	/**
	 * COLD rows whose object the given sweep did not see: either stale rows
	 * (file deleted or overwritten) or placeholders the sweep missed.
	 *
	 * @return list<FileRow>
	 */
	public function findColdWithUnseenObject(int $sweepId, int $afterFileId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.*')->from(self::TABLE, 'f')
			->innerJoin('f', 'nctier_objects', 'o', $qb->expr()->eq('o.id', 'f.object_id'))
			->where($qb->expr()->eq('f.state', $qb->createNamedParameter(FileState::COLD, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('o.last_seen_sweep', $qb->createNamedParameter($sweepId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('f.fileid', $qb->createNamedParameter($afterFileId, IQueryBuilder::PARAM_INT)))
			->orderBy('f.fileid', 'ASC')
			->setMaxResults($limit);
		return $this->many($qb);
	}

	public function countReferencingRows(int $objectId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('fileid', 'n'))->from(self::TABLE)
			->where($qb->expr()->eq('object_id', $qb->createNamedParameter($objectId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$n = (int)$result->fetchOne();
		$result->closeCursor();
		return $n;
	}

	/**
	 * Where the files referring to an object are, for messages to the
	 * administrator: "<owner>/<path>", or "file <id>" when the file cache does
	 * not know the file (any more).
	 *
	 * @return list<string>
	 */
	public function describeFilesOf(int $objectId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('n.fileid', 'f.path', 's.id AS storage_string')
			->from(self::TABLE, 'n')
			->leftJoin('n', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'n.fileid'))
			->leftJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
			->where($qb->expr()->eq('n.object_id', $qb->createNamedParameter($objectId, IQueryBuilder::PARAM_INT)))
			->orderBy('n.fileid', 'ASC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$files = [];
		while ($row = $result->fetch()) {
			if ($row['path'] === null) {
				$files[] = 'file ' . $row['fileid'];
				continue;
			}
			$storage = (string)$row['storage_string'];
			$owner = str_starts_with($storage, 'home::') ? substr($storage, 6) : $storage;
			$files[] = $owner . '/' . $row['path'];
		}
		$result->closeCursor();
		return $files;
	}

	/**
	 * The index state of every child of a folder (null for hot files), in one
	 * query, for folder listings.
	 *
	 * @return array<int, ?int>
	 */
	public function statesOfChildren(int $folderId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.fileid', 'n.state')->from('filecache', 'f')
			->leftJoin('f', self::TABLE, 'n', $qb->expr()->eq('n.fileid', 'f.fileid'))
			->where($qb->expr()->eq('f.parent', $qb->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$states = [];
		while ($row = $result->fetch()) {
			$states[(int)$row['fileid']] = $row['state'] === null ? null : (int)$row['state'];
		}
		$result->closeCursor();
		return $states;
	}

	/**
	 * The file id of a path in the file cache, for a copy that has just
	 * been made.
	 */
	public function fileIdAt(int $storageId, string $path): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('fileid')->from('filecache')
			->where($qb->expr()->eq('storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('path_hash', $qb->createNamedParameter(md5($path))));
		$result = $qb->executeQuery();
		$fileId = $result->fetchOne();
		$result->closeCursor();
		return $fileId === false ? null : (int)$fileId;
	}

	/**
	 * @return array<string, array{count: int, bytes: int}> keyed by state name
	 */
	public function statistics(): array {
		// Only files that still exist: rows of deleted files stay until the
		// next sweep removes them, and must not count towards the cache budget.
		$qb = $this->db->getQueryBuilder();
		$qb->select('i.state')
			->selectAlias($qb->func()->count('i.fileid'), 'files')
			->selectAlias($qb->func()->sum('i.local_size'), 'bytes')
			->from(self::TABLE, 'i')
			->innerJoin('i', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'i.fileid'))
			->groupBy('i.state');
		$result = $qb->executeQuery();
		$stats = [];
		while ($row = $result->fetch()) {
			$stats[FileState::name((int)$row['state'])] = ['count' => (int)$row['files'], 'bytes' => (int)$row['bytes']];
		}
		$result->closeCursor();
		return $stats;
	}

	/**
	 * The size of the files in the users' folders: the folder "files" of every
	 * home storage, whose size Nextcloud keeps. Cold files count at their full
	 * size. One lookup per user, by the index of the file cache.
	 */
	public function sizeOfUserFolders(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->sum('f.size'), 'bytes')
			->from('storages', 's')
			->innerJoin('s', 'filecache', 'f', $qb->expr()->andX(
				$qb->expr()->eq('f.storage', 's.numeric_id'),
				$qb->expr()->eq('f.path_hash', $qb->createNamedParameter(md5('files'))),
			))
			->where($qb->expr()->like('s.id', $qb->createNamedParameter($this->db->escapeLikeParameter('home::') . '%')))
			// A folder that was never scanned has no size yet (-1).
			->andWhere($qb->expr()->gt('f.size', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$bytes = (int)$result->fetchOne();
		$result->closeCursor();
		return $bytes;
	}

	/**
	 * Cold files and local copies in the users' folders, as sizeOfUserFolders()
	 * counts them: not in trash bins, versions, group folders or other storages.
	 *
	 * @return array<string, int> bytes, keyed by state name
	 */
	public function statisticsOfUserFolders(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('i.state')
			->selectAlias($qb->func()->sum('i.local_size'), 'bytes')
			->from(self::TABLE, 'i')
			->innerJoin('i', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'i.fileid'))
			->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
			->where($qb->expr()->like('s.id', $qb->createNamedParameter($this->db->escapeLikeParameter('home::') . '%')))
			->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')))
			->groupBy('i.state');
		$result = $qb->executeQuery();
		$bytes = [];
		while ($row = $result->fetch()) {
			$bytes[FileState::name((int)$row['state'])] = (int)$row['bytes'];
		}
		$result->closeCursor();
		return $bytes;
	}

	/**
	 * @return list<FileRow>
	 */
	private function many(IQueryBuilder $qb): array {
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = FileRow::fromRow($row);
		}
		$result->closeCursor();
		return $rows;
	}
}

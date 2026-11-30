<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Db;

use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IMimeTypeLoader;
use OCP\IDBConnection;

/**
 * Files and folders kept local (design §8.5). A pinned folder keeps
 * everything below it local.
 */
class PinRepository {
	private const TABLE = 'nctier_pins';
	private const FOLDER = 'httpd/unix-directory';

	public function __construct(
		private readonly IDBConnection $db,
		private readonly IMimeTypeLoader $mimeTypes,
	) {
	}

	public function pin(int $fileId, string $uid, int $now): void {
		$qb = $this->db->getQueryBuilder();
		try {
			$qb->insert(self::TABLE)->values([
				'fileid' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'created_by' => $qb->createNamedParameter(mb_substr($uid, 0, 64)),
				'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}
	}

	public function unpin(int $fileId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function isPinned(int $fileId): bool {
		return $this->pinnedAmong([$fileId]) !== [];
	}

	/**
	 * @param list<int> $fileIds
	 * @return list<int> those that are pinned themselves
	 */
	public function pinnedAmong(array $fileIds): array {
		$found = [];
		foreach (array_chunk($fileIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('fileid')->from(self::TABLE)
				->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $qb->executeQuery();
			while (($id = $result->fetchOne()) !== false) {
				$found[] = (int)$id;
			}
			$result->closeCursor();
		}
		return $found;
	}

	/**
	 * Pinned children of a folder, in one query (for folder listings).
	 *
	 * @return list<int>
	 */
	public function pinnedChildren(int $folderId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.fileid')->from(self::TABLE, 'p')
			->innerJoin('p', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'p.fileid'))
			->where($qb->expr()->eq('f.parent', $qb->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$ids = [];
		while (($id = $result->fetchOne()) !== false) {
			$ids[] = (int)$id;
		}
		$result->closeCursor();
		return $ids;
	}

	/**
	 * Paths (inside the storage) of the pinned folders of one storage.
	 *
	 * @return list<string>
	 */
	public function pinnedFolderPaths(int $storageId): array {
		if (!$this->mimeTypes->exists(self::FOLDER)) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.path')->from(self::TABLE, 'p')
			->innerJoin('p', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'p.fileid'))
			->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('f.mimetype', $qb->createNamedParameter($this->mimeTypes->getId(self::FOLDER), IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$paths = [];
		while (($path = $result->fetchOne()) !== false) {
			$paths[] = (string)$path;
		}
		$result->closeCursor();
		return $paths;
	}

	/**
	 * Is a file (or folder) at $path of storage $storageId kept local, by a
	 * pin of its own or of a folder above it?
	 */
	public function keepsLocal(int $storageId, int $fileId, string $path): bool {
		return $this->isPinned($fileId) || self::under($path, $this->pinnedFolderPaths($storageId)) !== null;
	}

	/**
	 * The pinned folder (one of $folderPaths) that $path lies in, if any.
	 * The root of a storage, such as an external storage's, has the path ''
	 * and holds everything else in it.
	 *
	 * @param list<string> $folderPaths
	 */
	public static function under(string $path, array $folderPaths): ?string {
		foreach ($folderPaths as $folder) {
			if ($folder === '' ? $path !== '' : str_starts_with($path, $folder . '/')) {
				return $folder;
			}
		}
		return null;
	}

	/**
	 * Where a file or folder lives: its storage and path in Nextcloud's file
	 * cache, whoever looks at it (owner or share recipient).
	 *
	 * @return array{storage: int, path: string}|null
	 */
	public function location(int $fileId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('storage', 'path')->from('filecache')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : ['storage' => (int)$row['storage'], 'path' => (string)$row['path']];
	}

	public function keepsLocalById(int $fileId): bool {
		if ($this->isPinned($fileId)) {
			return true;
		}
		$location = $this->location($fileId);
		return $location !== null && self::under($location['path'], $this->pinnedFolderPaths($location['storage'])) !== null;
	}

	/**
	 * Files kept local that are cold all the same: pinned cold files, and cold
	 * files below folders kept local. They got there after the pin (moved,
	 * copied or restored into such a folder), or their recall failed.
	 *
	 * @return list<int>
	 */
	public function coldKeptLocal(int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('n.fileid')->from(self::TABLE, 'p')
			->innerJoin('p', 'nctier_files', 'n', $qb->expr()->eq('n.fileid', 'p.fileid'))
			->where($qb->expr()->eq('n.state', $qb->createNamedParameter(FileState::COLD, IQueryBuilder::PARAM_INT)))
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$ids = [];
		while (($id = $result->fetchOne()) !== false) {
			$ids[(int)$id] = true;
		}
		$result->closeCursor();
		foreach ($this->pinnedFolders() as $folder) {
			if (count($ids) >= $limit) {
				break;
			}
			foreach ($this->coldFilesBelow($folder['storage'], $folder['path'], $limit - count($ids)) as $id) {
				$ids[$id] = true;
			}
		}
		return array_keys($ids);
	}

	/**
	 * @return list<array{storage: int, path: string}>
	 */
	private function pinnedFolders(): array {
		if (!$this->mimeTypes->exists(self::FOLDER)) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.storage', 'f.path')->from(self::TABLE, 'p')
			->innerJoin('p', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'p.fileid'))
			->where($qb->expr()->eq('f.mimetype', $qb->createNamedParameter($this->mimeTypes->getId(self::FOLDER), IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$folders = [];
		while ($row = $result->fetch()) {
			$folders[] = ['storage' => (int)$row['storage'], 'path' => (string)$row['path']];
		}
		$result->closeCursor();
		return $folders;
	}

	/**
	 * Cold files below a folder of a storage.
	 *
	 * @return list<int>
	 */
	public function coldFilesBelow(int $storageId, string $folderPath, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('n.fileid')->from('nctier_files', 'n')
			->innerJoin('n', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'n.fileid'))
			->where($qb->expr()->eq('n.state', $qb->createNamedParameter(FileState::COLD, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('f.storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->setMaxResults($limit);
		// Below the root of a storage (path '') is all of it.
		if ($folderPath !== '') {
			$qb->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter($this->db->escapeLikeParameter($folderPath) . '/%')));
		}
		$result = $qb->executeQuery();
		$ids = [];
		while (($id = $result->fetchOne()) !== false) {
			$ids[] = (int)$id;
		}
		$result->closeCursor();
		return $ids;
	}

	/**
	 * Forget pins of files and folders that no longer exist.
	 */
	public function deleteOrphans(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.fileid')->from(self::TABLE, 'p')
			->leftJoin('p', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'p.fileid'))
			->where($qb->expr()->isNull('f.fileid'));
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

	public function count(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('fileid'))->from(self::TABLE);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}

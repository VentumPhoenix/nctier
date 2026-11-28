<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Storage\TieringWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * Finds a file through its owner's home storage, never through a share: the
 * internal path must be relative to the storage that holds the file.
 */
class FileResolver {
	public function __construct(
		private readonly IDBConnection $db,
		private readonly IRootFolder $rootFolder,
		private readonly IUserManager $userManager,
	) {
	}

	public function resolve(int $fileId): ?ResolvedFile {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.storage', 's.id')
			->from('filecache', 'f')
			->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
			->where($qb->expr()->eq('f.fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		$numericStorage = (int)$row['storage'];
		$uid = str_starts_with((string)$row['id'], 'home::')
			? substr((string)$row['id'], strlen('home::'))
			: $this->homeOwnerFromMounts($numericStorage);
		if ($uid === null || !$this->userManager->userExists($uid)) {
			return null;
		}
		foreach ($this->rootFolder->getUserFolder($uid)->getById($fileId) as $node) {
			if (!$node instanceof File || $node->getStorage()->getCache()->getNumericStorageId() !== $numericStorage) {
				continue;
			}
			$wrapper = $node->getStorage()->getInstanceOfStorage(TieringWrapper::class);
			if ($wrapper instanceof TieringWrapper) {
				return new ResolvedFile($uid, $node, $wrapper, $node->getInternalPath(), $numericStorage);
			}
		}
		return null;
	}

	/**
	 * Owner of a home storage whose id Nextcloud stored hashed (long user ids):
	 * the user whose home mount ("/<uid>/") uses this storage.
	 */
	private function homeOwnerFromMounts(int $numericStorage): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('user_id', 'mount_point')->from('mounts')
			->where($qb->expr()->eq('storage_id', $qb->createNamedParameter($numericStorage, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$owner = null;
		while ($row = $result->fetch()) {
			if ($row['mount_point'] === '/' . $row['user_id'] . '/') {
				$owner = (string)$row['user_id'];
				break;
			}
		}
		$result->closeCursor();
		return $owner;
	}
}

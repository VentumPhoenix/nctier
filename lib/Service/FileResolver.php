<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OC\Files\Storage\Local;
use OCA\NcTier\Storage\TieringWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * Finds a file through its owner's home storage, never through a share: the
 * internal path must be relative to the storage that holds the file.
 */
class FileResolver {
	/** @var array<string, TieringWrapper> */
	private array $wrappers = [];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly IRootFolder $rootFolder,
		private readonly IUserManager $userManager,
		private readonly TieringContext $tiering,
		private readonly IConfig $config,
	) {
	}

	/**
	 * A file in a user's home folder, which nctier tiers.
	 */
	public function resolve(int $fileId): ?ResolvedFile {
		$row = $this->storageOf($fileId);
		if ($row === null) {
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
	 * Where the bytes of a file are, wherever nctier serves it: in a home
	 * folder, or in another storage of type Local, which a group folder
	 * (inside the data directory's storage) or an external storage is. The
	 * latter through a storage on the same root, which has the same storage
	 * id as the one Nextcloud mounts, so the same file cache and locks.
	 */
	public function locate(int $fileId): ?FileLocation {
		$file = $this->resolve($fileId);
		if ($file !== null) {
			return new FileLocation($file->wrapper, $file->internalPath, $file->storageId, true, $file->node->getPath());
		}
		$row = $this->storageOf($fileId);
		if ($row === null || !str_starts_with((string)$row['id'], 'local::')) {
			return null;
		}
		$root = rtrim(substr((string)$row['id'], strlen('local::')), '/');
		if ($root === '' || !is_dir($root)) {
			return null;
		}
		$dataDirectory = rtrim($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'), '/');
		$wrapper = $this->wrappers[$root] ??= new TieringWrapper([
			'storage' => new Local(['datadir' => $root]),
			'nctier' => $this->tiering,
			'nctier_root' => $root === $dataDirectory,
		]);
		return new FileLocation($wrapper, (string)$row['path'], (int)$row['storage'], false, $root . '/' . $row['path']);
	}

	/**
	 * @return ?array{storage: int|string, id: string, path: string}
	 */
	private function storageOf(int $fileId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.storage', 'f.path', 's.id')
			->from('filecache', 'f')
			->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
			->where($qb->expr()->eq('f.fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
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

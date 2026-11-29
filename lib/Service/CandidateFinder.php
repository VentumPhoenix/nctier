<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\PinRepository;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IMimeTypeLoader;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;

/**
 * Selects files that are cold by policy (design §8.2).
 */
class CandidateFinder {
	public function __construct(
		private readonly IDBConnection $db,
		private readonly IMimeTypeLoader $mimeTypes,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly Settings $settings,
		private readonly PinRepository $pins,
	) {
	}

	/**
	 * Users whose home folders may be tiered, with their home storage id.
	 *
	 * @return \Generator<string, int> uid => numeric storage id
	 */
	public function users(?string $onlyUser = null): \Generator {
		$excluded = array_flip($this->settings->excludedUsers());
		$included = $this->settings->includedGroups();
		$excludedGroups = $this->settings->excludedGroups();
		$users = [];
		if ($onlyUser !== null) {
			$user = $this->userManager->get($onlyUser);
			if ($user !== null) {
				$users[] = $user;
			}
		} else {
			// All users, not only "seen" ones: files can arrive through shares
			// or admin tools before a user ever logs in. Users without a home
			// storage are skipped below.
			$this->userManager->callForAllUsers(function (IUser $user) use (&$users): void {
				$users[] = $user;
			});
		}
		foreach ($users as $user) {
			$uid = $user->getUID();
			if (isset($excluded[$uid])) {
				continue;
			}
			$groups = $this->groupManager->getUserGroupIds($user);
			if ($included !== [] && array_intersect($included, $groups) === []) {
				continue;
			}
			if (array_intersect($excludedGroups, $groups) !== []) {
				continue;
			}
			$storageId = $this->homeStorageId($uid);
			if ($storageId !== null) {
				yield $uid => $storageId;
			}
		}
	}

	/**
	 * One page of candidates in a home storage, the largest first.
	 *
	 * That is the order of the file cache's index on storage, size and file
	 * id, so every page is read from it in order and the query stops after
	 * $limit rows, however many files the server holds (design §8.2).
	 *
	 * @param ?array{size: int, fileid: int} $after where the page starts: the
	 *        `next` of the page before, null for the first
	 */
	public function page(int $storageId, int $now, ?array $after, int $limit): CandidatePage {
		$cutoff = $now - $this->settings->minAgeDays() * 86400;
		[$parts, $types, $extensions] = $this->mimeTypeIds();
		if ($parts === [] && $types === [] && $extensions === []) {
			return new CandidatePage([], null);
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('f.fileid', 'f.path', 'f.size', 'f.mtime')
			->from('filecache', 'f')
			->leftJoin('f', 'nctier_files', 'n', $qb->expr()->eq('n.fileid', 'f.fileid'))
			->leftJoin('f', 'nctier_access', 'a', $qb->expr()->eq('a.fileid', 'f.fileid'))
			->leftJoin('f', 'filecache_extended', 'e', $qb->expr()->eq('e.fileid', 'f.fileid'))
			->leftJoin('f', 'nctier_pins', 'pn', $qb->expr()->eq('pn.fileid', 'f.fileid'))
			->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')))
			->andWhere($qb->expr()->gte('f.size', $qb->createNamedParameter($this->settings->minSizeBytes(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('f.mtime', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('f.storage_mtime', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('f.encrypted', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('n.fileid'))
			// Kept local by a user (design §8.5); pinned folders are checked below.
			->andWhere($qb->expr()->isNull('pn.fileid'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('a.last_access'),
				$qb->expr()->lte('a.last_access', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)),
			))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('e.upload_time'),
				$qb->expr()->lte('e.upload_time', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)),
			))
			->orderBy('f.size', 'DESC')
			->addOrderBy('f.fileid', 'DESC')
			->setMaxResults($limit);
		if ($after !== null) {
			// Smaller, or as large with a lower file id: written out, as MySQL
			// and MariaDB use no index range for (size, fileid) < (?, ?).
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->lt('f.size', $qb->createNamedParameter($after['size'], IQueryBuilder::PARAM_INT)),
				$qb->expr()->andX(
					$qb->expr()->eq('f.size', $qb->createNamedParameter($after['size'], IQueryBuilder::PARAM_INT)),
					$qb->expr()->lt('f.fileid', $qb->createNamedParameter($after['fileid'], IQueryBuilder::PARAM_INT)),
				),
			));
		}

		$mimeFilter = [];
		if ($parts !== []) {
			$mimeFilter[] = $qb->expr()->in('f.mimepart', $qb->createNamedParameter($parts, IQueryBuilder::PARAM_INT_ARRAY));
		}
		if ($types !== []) {
			$mimeFilter[] = $qb->expr()->in('f.mimetype', $qb->createNamedParameter($types, IQueryBuilder::PARAM_INT_ARRAY));
		}
		foreach ($extensions as $extension) {
			$mimeFilter[] = $qb->expr()->like($qb->func()->lower('f.name'), $qb->createNamedParameter('%.' . $this->db->escapeLikeParameter($extension)));
		}
		$qb->andWhere($qb->expr()->orX(...$mimeFilter));

		$pinnedFolders = $this->pins->pinnedFolderPaths($storageId);
		$result = $qb->executeQuery();
		$rows = [];
		$read = 0;
		$last = null;
		while ($row = $result->fetch()) {
			$read++;
			$last = ['size' => (int)$row['size'], 'fileid' => (int)$row['fileid']];
			$path = (string)$row['path'];
			// Left out here, not in the query; the next page starts after
			// them all the same.
			if ($this->isExcludedPath(substr($path, strlen('files/'))) || PinRepository::under($path, $pinnedFolders) !== null) {
				continue;
			}
			$rows[] = ['fileid' => (int)$row['fileid'], 'path' => $path, 'size' => (int)$row['size'], 'mtime' => (int)$row['mtime']];
		}
		$result->closeCursor();
		return new CandidatePage($rows, $read < $limit ? null : $last);
	}

	/**
	 * Has the file been read recently according to the file system? Only used
	 * when enabled, for files nctier never saw being read (design §8.1).
	 */
	public function recentlyAccessedOnDisk(string $physical, int $now): bool {
		if (!$this->settings->useFilesystemAtime()) {
			return false;
		}
		clearstatcache(true, $physical);
		$atime = @fileatime($physical);
		return $atime !== false && $atime > $now - $this->settings->minAgeDays() * 86400;
	}

	public function isExcludedPath(string $relativePath): bool {
		foreach ($this->settings->excludedPaths() as $pattern) {
			$pattern = trim($pattern, '/');
			if ($pattern === '') {
				continue;
			}
			if (fnmatch($pattern, $relativePath) || fnmatch($pattern . '/*', $relativePath) || str_starts_with($relativePath, $pattern . '/')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array{0: list<int>, 1: list<int>, 2: list<string>} mimepart ids, mimetype ids, file name endings
	 */
	private function mimeTypeIds(): array {
		$parts = [];
		$types = [];
		$extensions = [];
		foreach ($this->settings->mimeTypes() as $pattern) {
			$pattern = strtolower(trim($pattern));
			if ($pattern === '*' || $pattern === '*/*') {
				// Everything: match on any mimepart that exists.
				return [$this->allMimeParts(), [], []];
			}
			$extension = FileTypes::extension($pattern);
			if ($extension !== null) {
				$extensions[] = $extension;
				continue;
			}
			if (str_ends_with($pattern, '/*')) {
				$part = substr($pattern, 0, -2);
				if ($this->mimeTypes->exists($part)) {
					$parts[] = $this->mimeTypes->getId($part);
				}
			} elseif ($this->mimeTypes->exists($pattern)) {
				$types[] = $this->mimeTypes->getId($pattern);
			}
		}
		return [array_values(array_unique($parts)), array_values(array_unique($types)), array_values(array_unique($extensions))];
	}

	/**
	 * @return list<int>
	 */
	private function allMimeParts(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'mimetype')->from('mimetypes');
		$result = $qb->executeQuery();
		$ids = [];
		while ($row = $result->fetch()) {
			if (!str_contains((string)$row['mimetype'], '/') && $row['mimetype'] !== 'httpd') {
				$ids[] = (int)$row['id'];
			}
		}
		$result->closeCursor();
		return $ids;
	}

	private function homeStorageId(string $uid): ?int {
		$id = 'home::' . $uid;
		if (strlen($id) > 64) {
			// Nextcloud stores long storage ids as their MD5 (OC\Files\Cache\Storage::adjustStorageId).
			$id = md5($id);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('numeric_id')->from('storages')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$result = $qb->executeQuery();
		$id = $result->fetchOne();
		$result->closeCursor();
		return $id === false ? null : (int)$id;
	}
}

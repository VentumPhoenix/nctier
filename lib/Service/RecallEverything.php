<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OC\Files\Storage\Local;
use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCA\NcTier\Storage\TieringWrapper;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;

/**
 * Finds and brings back every cold file before the app is removed (design
 * §10.5), wherever the sweep would find one: in users' home folders, in
 * group folders, and in storages of type Local outside the data directory
 * (external storages).
 *
 * The placeholders on disk decide (P3), not the index: the index does not
 * know copies, trash bin items or versions. So this walks every home
 * directory, including `files_trashbin` and `files_versions`, and the
 * other storages whole.
 */
class RecallEverything {
	/** Where the group folders app keeps its folders, in the data directory. */
	private const GROUP_FOLDERS = '__groupfolders';

	/** @var list<ColdFile> */
	private array $found = [];
	/** @var list<string> */
	private array $damaged = [];
	/** @var array<string, true> physical paths seen, as storages may overlap */
	private array $seen = [];
	/** @var array<string, TieringWrapper> */
	private array $wrappers = [];

	public function __construct(
		private readonly PlaceholderProvider $placeholders,
		private readonly RecallService $recall,
		private readonly IUserManager $userManager,
		private readonly IRootFolder $rootFolder,
		private readonly TieringContext $tiering,
		private readonly IConfig $config,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * @return array{0: list<ColdFile>, 1: list<string>} cold files, and damaged placeholders that cannot be brought back
	 */
	public function findEverywhere(): array {
		$this->found = [];
		$this->damaged = [];
		$this->seen = [];
		$this->userManager->callForAllUsers(function (IUser $user): void {
			$home = realpath($user->getHome());
			if ($home !== false && is_dir($home)) {
				$this->walk($home, $home, $user->getUID(), null);
			}
		});

		$dataDirectory = rtrim($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'), '/');
		$realDataDirectory = realpath($dataDirectory);
		if ($realDataDirectory !== false && is_dir($realDataDirectory . '/' . self::GROUP_FOLDERS)) {
			// Group folders live in the storage of the data directory itself.
			$this->walk($realDataDirectory . '/' . self::GROUP_FOLDERS, $realDataDirectory, '', $dataDirectory);
		}
		foreach ($this->localStorageRoots() as $root) {
			$real = realpath($root);
			if ($real === false || !is_dir($real) || $realDataDirectory === false
				|| $real === $realDataDirectory || str_starts_with($real . '/', $realDataDirectory . '/')) {
				// Gone, or the data directory, whose homes and group folders
				// are walked above.
				continue;
			}
			$this->walk($real, $real, '', $root);
		}
		return [$this->found, $this->damaged];
	}

	/**
	 * Bring one file back, under Nextcloud's lock, with the same checks as
	 * any recall.
	 *
	 * @return ?string why it failed, or null
	 */
	public function recall(ColdFile $file): ?string {
		try {
			$wrapper = $file->storageRoot === null ? $this->homeWrapper($file->uid) : $this->storageWrapper($file->storageRoot);
			if (realpath($wrapper->physicalPath($file->path)) !== $file->physicalPath) {
				return 'its storage does not lead to this file';
			}
			$this->recall->recallInPlace($wrapper, $file->path, $file->placeholder, true);
			return null;
		} catch (\Throwable $e) {
			return $e->getMessage();
		}
	}

	/**
	 * @param string $base the directory that paths in the storage are relative to
	 * @param ?string $storageRoot the storage's root as Nextcloud names it, null for a home
	 */
	private function walk(string $start, string $base, string $uid, ?string $storageRoot): void {
		// Symbolic links are followed where Nextcloud follows them, as the
		// sweep does: then a file behind one can be cold too.
		$followSymlinks = $this->config->getSystemValueBool('localstorage.allowsymlinks', false);
		$visited = [(string)realpath($start) => true];
		$stack = [$start];
		while ($stack !== []) {
			$dir = array_pop($stack);
			foreach (scandir($dir) ?: [] as $name) {
				if ($name === '.' || $name === '..' || PlaceholderFile::isTempName($name)) {
					continue;
				}
				// Paths go through the link, as Nextcloud's do.
				$path = $dir . '/' . $name;
				if (is_link($path) && !$followSymlinks) {
					continue;
				}
				if (is_dir($path)) {
					$real = realpath($path);
					if ($real !== false && !isset($visited[$real])) {
						$visited[$real] = true;
						$stack[] = $path;
					}
				} elseif (is_file($path) && (int)@filesize($path) >= PlaceholderFormat::MIN_FILE_SIZE) {
					$this->inspect($path, $base, $uid, $storageRoot);
				}
			}
		}
	}

	private function inspect(string $path, string $base, string $uid, ?string $storageRoot): void {
		// Once, however many links lead to it.
		$physical = realpath($path);
		if ($physical === false || isset($this->seen[$physical])) {
			return;
		}
		$this->seen[$physical] = true;
		try {
			$placeholder = $this->placeholders->files()->readFromPath($path);
		} catch (InvalidPlaceholderException $e) {
			$this->damaged[] = $path . ': ' . $e->getMessage();
			return;
		}
		if ($placeholder !== null) {
			$this->found[] = new ColdFile($uid, substr($path, strlen($base) + 1), $physical, $placeholder, $storageRoot);
		}
	}

	private function homeWrapper(string $uid): TieringWrapper {
		if (!isset($this->wrappers['home::' . $uid])) {
			$storage = $this->rootFolder->getUserFolder($uid)->getStorage();
			$wrapper = $storage->getInstanceOfStorage(TieringWrapper::class);
			if (!$wrapper instanceof TieringWrapper) {
				throw new \RuntimeException('The home storage of ' . $uid . ' is not wrapped by nctier');
			}
			$this->wrappers['home::' . $uid] = $wrapper;
		}
		return $this->wrappers['home::' . $uid];
	}

	/**
	 * A storage of type Local on the same root has the same storage id as the
	 * one Nextcloud mounts, so the same file cache and the same locks.
	 */
	private function storageWrapper(string $root): TieringWrapper {
		return $this->wrappers['local::' . $root] ??= new TieringWrapper([
			'storage' => new Local(['datadir' => $root]),
			'nctier' => $this->tiering,
		]);
	}

	/**
	 * @return list<string> the roots of all storages of type Local
	 */
	private function localStorageRoots(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('storages')
			->where($qb->expr()->like('id', $qb->createNamedParameter('local::%')));
		$result = $qb->executeQuery();
		$roots = [];
		while (($id = $result->fetchOne()) !== false) {
			$roots[] = rtrim(substr((string)$id, strlen('local::')), '/');
		}
		$result->closeCursor();
		return $roots;
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCA\NcTier\Storage\TieringWrapper;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserManager;

/**
 * Finds and brings back every cold file in users' home folders before the
 * app is removed (design §10.5).
 *
 * The placeholders on disk decide (P3), not the index: the index does not
 * know copies, trash bin items or versions. So this walks every home
 * directory, including `files_trashbin` and `files_versions`.
 */
class RecallEverything {
	/** @var list<ColdFile> */
	private array $found = [];
	/** @var list<string> */
	private array $damaged = [];
	/** @var array<string, TieringWrapper> */
	private array $wrappers = [];

	public function __construct(
		private readonly PlaceholderProvider $placeholders,
		private readonly RecallService $recall,
		private readonly IUserManager $userManager,
		private readonly IRootFolder $rootFolder,
	) {
	}

	/**
	 * @return array{0: list<ColdFile>, 1: list<string>} cold files, and damaged placeholders that cannot be brought back
	 */
	public function findInHomes(): array {
		$this->found = [];
		$this->damaged = [];
		$this->userManager->callForAllUsers(function (IUser $user): void {
			$home = realpath($user->getHome());
			if ($home !== false && is_dir($home)) {
				$this->walk($user->getUID(), $home);
			}
		});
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
			$wrapper = $this->homeWrapper($file->uid);
			if (realpath($wrapper->physicalPath($file->path)) !== $file->physicalPath) {
				return 'the home storage of ' . $file->uid . ' does not lead to this file';
			}
			$this->recall->recallInPlace($wrapper, $file->path, $file->placeholder, true);
			return null;
		} catch (\Throwable $e) {
			return $e->getMessage();
		}
	}

	private function walk(string $uid, string $home): void {
		$stack = [$home];
		while ($stack !== []) {
			$dir = array_pop($stack);
			foreach (scandir($dir) ?: [] as $name) {
				if ($name === '.' || $name === '..' || PlaceholderFile::isTempName($name)) {
					continue;
				}
				$path = $dir . '/' . $name;
				if (is_link($path)) {
					continue;
				}
				if (is_dir($path)) {
					$stack[] = $path;
				} elseif (is_file($path) && (int)@filesize($path) >= PlaceholderFormat::MIN_FILE_SIZE) {
					$this->inspect($uid, $home, $path);
				}
			}
		}
	}

	private function inspect(string $uid, string $home, string $path): void {
		try {
			$placeholder = $this->placeholders->files()->readFromPath($path);
		} catch (InvalidPlaceholderException $e) {
			$this->damaged[] = $path . ': ' . $e->getMessage();
			return;
		}
		if ($placeholder !== null) {
			$this->found[] = new ColdFile($uid, substr($path, strlen($home) + 1), $path, $placeholder);
		}
	}

	private function homeWrapper(string $uid): TieringWrapper {
		if (!isset($this->wrappers[$uid])) {
			$storage = $this->rootFolder->getUserFolder($uid)->getStorage();
			$wrapper = $storage->getInstanceOfStorage(TieringWrapper::class);
			if (!$wrapper instanceof TieringWrapper) {
				throw new \RuntimeException('The home storage of ' . $uid . ' is not wrapped by nctier');
			}
			$this->wrappers[$uid] = $wrapper;
		}
		return $this->wrappers[$uid];
	}
}

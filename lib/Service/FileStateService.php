<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileRow;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\PinRepository;
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCA\NcTier\Storage\TieringWrapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;

/**
 * What users see of tiering in the Files app (design §8.5): whether a file
 * is cold, and keeping files and folders local.
 */
class FileStateService {
	public const HOT = 'hot';
	public const CACHED = 'cached';
	public const COLD = 'cold';
	public const FOLDER = 'folder';

	/** Recalls queued at once when a folder is pinned; the rest follow later. */
	private const RECALL_BATCH = 10_000;

	public function __construct(
		private readonly FileIndex $index,
		private readonly PinRepository $pins,
		private readonly RecallQueue $queue,
		private readonly FileResolver $resolver,
		private readonly PlaceholderProvider $placeholders,
		private readonly ObjectRepository $objects,
		private readonly TieringContext $tiering,
		private readonly StoreProvider $stores,
		private readonly Settings $settings,
		private readonly ITimeFactory $time,
	) {
	}

	/**
	 * @return array{fileId: int, isFolder: bool, state: string, recalling: bool, pinned: bool, pinnedVia: ?string,
	 *     canPin: bool, eligible: bool, notEligibleBecause: ?string, nasOffline: bool}
	 */
	public function describe(Node $node): array {
		$fileId = (int)$node->getId();
		$isFolder = $node instanceof Folder;
		$location = $this->pins->location($fileId);
		$pinnedVia = null;
		$pinned = $this->pins->isPinned($fileId);
		if (!$pinned && $location !== null) {
			$folder = PinRepository::under($location['path'], $this->pins->pinnedFolderPaths($location['storage']));
			// The root of a storage has no name of its own: its mount point's.
			$pinnedVia = match ($folder) {
				null => null,
				'' => basename(rtrim($node->getMountPoint()->getMountPoint(), '/')),
				default => basename($folder),
			};
		}
		[$eligible, $because] = $isFolder ? [false, 'folder'] : $this->eligibility($node);
		return [
			'fileId' => $fileId,
			'isFolder' => $isFolder,
			'state' => $isFolder ? self::FOLDER : $this->stateOf($fileId),
			'recalling' => !$isFolder && $this->queue->isQueued($fileId),
			'pinned' => $pinned,
			'pinnedVia' => $pinnedVia,
			'canPin' => $this->canPin($node),
			'eligible' => $eligible,
			'notEligibleBecause' => $because,
			// As far as known: cold files cannot be opened then (design §10.1).
			'nasOffline' => $this->stores->offlineSince() !== null,
		];
	}

	public function canPin(Node $node): bool {
		return $this->settings->allowUserPins() && $node->isUpdateable();
	}

	/**
	 * Keep a file or folder local, or stop doing so. Pinning brings back what
	 * is cold: the file, or the cold files in the folder.
	 */
	public function setPinned(Node $node, string $uid, bool $pinned): void {
		$fileId = (int)$node->getId();
		if (!$pinned) {
			$this->pins->unpin($fileId);
			return;
		}
		$now = $this->time->getTime();
		$this->pins->pin($fileId, $uid, $now);
		if ($node instanceof File) {
			if ($this->stateOf($fileId) === self::COLD) {
				$this->queue->request($fileId, $now);
			}
			return;
		}
		$location = $this->pins->location($fileId);
		if ($location !== null) {
			foreach ($this->pins->coldFilesBelow($location['storage'], $location['path'], self::RECALL_BATCH) as $coldFileId) {
				$this->queue->request($coldFileId, $now);
			}
		}
	}

	/**
	 * After a copy. A copy of a cold file is cold, and the file list shows it
	 * so at once; what lands in a folder kept local comes back.
	 */
	public function copied(Node $target): void {
		$this->indexNewCopies();
		if ($target instanceof File && $target->getSize() >= PlaceholderFormat::MIN_FILE_SIZE
			&& $this->index->get((int)$target->getId()) === null) {
			// Copied byte for byte by other wrappers, as into group folders.
			$this->syncIndex($target, null);
		}
		$this->arrived($target);
	}

	/**
	 * After a move, a copy or a restore from the trash bin: a cold file that
	 * now is in a folder kept local comes back.
	 */
	public function arrived(Node $node): void {
		$this->indexNewCopies();
		if ($this->pins->count() === 0) {
			return;
		}
		$fileId = (int)$node->getId();
		$location = $this->pins->location($fileId);
		if ($location === null || !$this->pins->keepsLocal($location['storage'], $fileId, $location['path'])) {
			return;
		}
		$now = $this->time->getTime();
		if ($node instanceof File) {
			if ($this->stateOf($fileId) === self::COLD) {
				$this->queue->request($fileId, $now);
			}
			return;
		}
		foreach ($this->pins->coldFilesBelow($location['storage'], $location['path'], self::RECALL_BATCH) as $coldFileId) {
			$this->queue->request($coldFileId, $now);
		}
	}

	/**
	 * After a write, or a touch, which follows restoring a version: an
	 * overwritten cold file is hot, a restored cold version is cold, and
	 * comes back if the file is kept local.
	 */
	public function contentChanged(Node $node): void {
		$this->indexNewCopies();
		if (!$node instanceof File) {
			return;
		}
		$row = $this->index->get((int)$node->getId());
		// Without a row, the file can only be cold if a placeholder was put
		// there whole: restoring a version moves the old file into place.
		if (($row !== null || $node->getSize() >= PlaceholderFormat::MIN_FILE_SIZE) && $this->syncIndex($node, $row)) {
			$this->arrived($node);
		}
	}

	/**
	 * Index the copies of cold files made in this process (TieringContext),
	 * now that Nextcloud has given them file ids.
	 */
	public function indexNewCopies(): void {
		$copies = $this->tiering->takeNewCopies();
		if ($copies === []) {
			return;
		}
		$now = $this->time->getTime();
		foreach ($copies as $copy) {
			$fileId = $this->index->fileIdAt($copy['storage'], $copy['path']);
			if ($fileId !== null) {
				$this->index->put($fileId, $copy['objectId'], FileState::COLD, $copy['storage'], $copy['size'], $copy['mtime'], 0, null, $now);
			}
		}
	}

	/**
	 * Daily: files kept local that are cold all the same come back, however
	 * they got there (moved into a folder kept local by another app,
	 * restored, a recall that failed).
	 *
	 * @return int the number of files queued
	 */
	public function bringBackKeptLocal(): int {
		if ($this->pins->count() === 0) {
			return 0;
		}
		$now = $this->time->getTime();
		$fileIds = $this->pins->coldKeptLocal(self::RECALL_BATCH);
		foreach ($fileIds as $fileId) {
			$this->queue->request($fileId, $now);
		}
		return count($fileIds);
	}

	/**
	 * Make the index say what the file on disk is: cold with its object, or
	 * hot (no row). Only what is certain is written; a damaged or unreadable
	 * file is left to the sweep. Reads the file's first bytes through its own
	 * storage; only for a placeholder it asks the database for its object.
	 *
	 * @return bool whether the index has the file as cold now
	 */
	private function syncIndex(File $node, ?FileRow $row): bool {
		$located = TieringWrapper::below($node->getStorage(), $node->getInternalPath());
		if ($located === null) {
			return false;
		}
		[$wrapper, $path] = $located;
		try {
			$placeholder = $wrapper->probe($path);
		} catch (\Throwable) {
			return false;
		}
		if ($placeholder === null) {
			if ($row !== null) {
				// Overwritten: hot now. The old content is a version, or gone.
				$this->index->deleteIf($row->fileId, $row->objectId, $row->state);
			}
			return false;
		}
		$object = $this->objects->findByKey($placeholder->storeId, $placeholder->objectKey);
		if ($object === null) {
			// Not one of this store's objects: the sweep reports it.
			return false;
		}
		if ($row === null || $row->objectId !== $object->id || $row->state !== FileState::COLD) {
			// The time on disk, as Nextcloud records it: a copy made byte for
			// byte is newer than the file it copies.
			$physical = $wrapper->physicalPath($path);
			clearstatcache(true, $physical);
			$mtime = @filemtime($physical);
			$this->index->put((int)$node->getId(), $object->id, FileState::COLD, $wrapper->getCache()->getNumericStorageId(),
				$placeholder->size, $mtime === false ? $placeholder->mtime : $mtime, 0, null, $this->time->getTime());
		}
		return true;
	}

	/**
	 * A cold file in what a ZIP download of a folder contains: all of it, or
	 * the entries named. Index queries only.
	 *
	 * @param list<string> $names
	 */
	public function aColdFileIn(Folder $folder, array $names): ?int {
		$nodes = [];
		foreach ($names === [] ? [null] : $names as $name) {
			try {
				$nodes[] = $name === null ? $folder : $folder->get($name);
			} catch (\Throwable) {
				// Not there: the download itself reports it.
			}
		}
		foreach ($nodes as $node) {
			$fileId = (int)$node->getId();
			if ($node instanceof File) {
				if ($this->index->get($fileId)?->state === FileState::COLD) {
					return $fileId;
				}
				continue;
			}
			$location = $this->pins->location($fileId);
			$cold = $location === null ? [] : $this->pins->coldFilesBelow($location['storage'], $location['path'], 1);
			if ($cold !== []) {
				return $cold[0];
			}
		}
		return null;
	}

	/**
	 * Ask for a cold file to be brought back by the next recall run.
	 */
	public function requestRecall(File $file): bool {
		$fileId = (int)$file->getId();
		if ($this->stateOf($fileId) !== self::COLD) {
			return false;
		}
		$this->queue->request($fileId, $this->time->getTime());
		return true;
	}

	/**
	 * hot, cached or cold. The placeholder on disk decides where it can be
	 * read (files in home folders); otherwise the index.
	 */
	public function stateOf(int $fileId): string {
		$row = $this->index->get($fileId);
		$file = $this->resolver->locate($fileId);
		if ($file !== null) {
			try {
				if ($this->placeholders->files()->readFromPath($file->physicalPath()) !== null) {
					return self::COLD;
				}
			} catch (InvalidPlaceholderException) {
				return self::COLD;
			} catch (\Throwable) {
				// Not readable here: fall back to the index.
			}
			return $row !== null && $row->state === FileState::CACHED ? self::CACHED : self::HOT;
		}
		if ($row === null) {
			return self::HOT;
		}
		return $row->state === FileState::COLD ? self::COLD : self::CACHED;
	}

	/**
	 * @return array{0: bool, 1: ?string} may it be tiered, and if not, why ("type" or "size")
	 */
	private function eligibility(Node $node): array {
		if (!FileTypes::matches($this->settings->mimeTypes(), (string)$node->getMimetype(), $node->getName())) {
			return [false, 'type'];
		}
		if ($node->getSize() < $this->settings->minSizeBytes()) {
			return [false, 'size'];
		}
		return [true, null];
	}
}

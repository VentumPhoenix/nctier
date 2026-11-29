<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Db\PinRepository;
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Placeholder\InvalidPlaceholderException;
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
		private readonly Settings $settings,
		private readonly ITimeFactory $time,
	) {
	}

	/**
	 * @return array{fileId: int, isFolder: bool, state: string, recalling: bool, pinned: bool, pinnedVia: ?string,
	 *     canPin: bool, eligible: bool, notEligibleBecause: ?string}
	 */
	public function describe(Node $node): array {
		$fileId = (int)$node->getId();
		$isFolder = $node instanceof Folder;
		$location = $this->pins->location($fileId);
		$pinnedVia = null;
		$pinned = $this->pins->isPinned($fileId);
		if (!$pinned && $location !== null) {
			$folder = PinRepository::under($location['path'], $this->pins->pinnedFolderPaths($location['storage']));
			$pinnedVia = $folder === null ? null : basename($folder);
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
		$file = $this->resolver->resolve($fileId);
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

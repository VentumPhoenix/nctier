<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Dav;

use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\Node;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Db\PinRepository;
use OCA\NcTier\Service\StoreProvider;
use Sabre\DAV\INode;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;

/**
 * WebDAV properties for the Files app (design §8.5):
 *
 * - nc:nctier-state   hot, cached (a local copy, also on the NAS), cold, or folder
 * - nc:nctier-pinned  true if a user keeps it local
 * - nc:nctier-offline true while the NAS cannot be reached, as far as known:
 *   cold files cannot be opened then (§10.1)
 *
 * Listing a folder asks the database once for all its children.
 */
class FileStatePlugin extends ServerPlugin {
	public const STATE = '{http://nextcloud.org/ns}nctier-state';
	public const PINNED = '{http://nextcloud.org/ns}nctier-pinned';
	public const OFFLINE = '{http://nextcloud.org/ns}nctier-offline';

	/** @var array<int, ?int> file id => index state, for the children of listed folders */
	private array $states = [];
	/** @var array<int, true> */
	private array $pinned = [];
	/** @var array<int, true> */
	private array $preloaded = [];
	private ?bool $offline = null;

	public function __construct(
		private readonly FileIndex $index,
		private readonly PinRepository $pins,
		private readonly StoreProvider $stores,
	) {
	}

	public function initialize(Server $server): void {
		$server->on('propFind', [$this, 'propFind']);
	}

	public function propFind(PropFind $propFind, INode $node): void {
		if (!$node instanceof Node || ($propFind->getStatus(self::STATE) === null && $propFind->getStatus(self::PINNED) === null
			&& $propFind->getStatus(self::OFFLINE) === null)) {
			return;
		}
		$fileId = $node->getId();
		if ($fileId === null) {
			return;
		}
		if ($node instanceof Directory) {
			if ($propFind->getDepth() !== 0 && !isset($this->preloaded[$fileId])) {
				$this->preload($fileId);
			}
			$propFind->handle(self::STATE, 'folder');
		} else {
			$propFind->handle(self::STATE, fn (): string => $this->state($fileId));
			$propFind->handle(self::OFFLINE, fn (): string => $this->isOffline() ? 'true' : 'false');
		}
		$propFind->handle(self::PINNED, fn (): string => $this->isPinned($fileId) ? 'true' : 'false');
	}

	private function preload(int $folderId): void {
		$this->preloaded[$folderId] = true;
		foreach ($this->index->statesOfChildren($folderId) as $fileId => $state) {
			$this->states[$fileId] = $state;
		}
		foreach ($this->pins->pinnedChildren($folderId) as $fileId) {
			$this->pinned[$fileId] = true;
		}
	}

	private function state(int $fileId): string {
		$state = array_key_exists($fileId, $this->states) ? $this->states[$fileId] : $this->index->get($fileId)?->state;
		return match ($state) {
			FileState::COLD => 'cold',
			FileState::CACHED => 'cached',
			default => 'hot',
		};
	}

	private function isOffline(): bool {
		return $this->offline ??= $this->stores->offlineSince() !== null;
	}

	private function isPinned(int $fileId): bool {
		if (array_key_exists($fileId, $this->states)) {
			return isset($this->pinned[$fileId]);
		}
		return $this->pins->isPinned($fileId);
	}
}

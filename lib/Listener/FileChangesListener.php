<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Listener;

use OCA\Files_Trashbin\Events\NodeRestoredEvent;
use OCA\NcTier\Service\FileStateService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeTouchedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * Keeps what users see right after they change files (design §8.5): a copy
 * of a cold file is cold, an overwritten cold file is hot, and a cold file
 * that lands in a folder kept local comes back. Never fails the user's
 * action; what is missed here, the daily housekeeping and tiering repair.
 *
 * @template-implements IEventListener<Event>
 */
class FileChangesListener implements IEventListener {
	public function __construct(
		private readonly FileStateService $states,
		private readonly IRootFolder $rootFolder,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		try {
			if ($event instanceof NodeCopiedEvent) {
				$this->states->copied($event->getTarget());
			} elseif ($event instanceof NodeRenamedEvent) {
				$this->states->arrived($event->getTarget());
			} elseif ($event instanceof NodeRestoredEvent) {
				// The trash bin hands over a node without a file id; its path
				// is right.
				$this->states->arrived($this->rootFolder->get($event->getTarget()->getPath()));
			} elseif ($event instanceof NodeWrittenEvent || $event instanceof NodeTouchedEvent) {
				$this->states->contentChanged($event->getNode());
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not update the state of a changed file: {message}', ['app' => 'nctier', 'message' => $e->getMessage(), 'exception' => $e]);
		}
	}
}

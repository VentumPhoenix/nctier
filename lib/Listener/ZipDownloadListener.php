<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Listener;

use OCA\NcTier\Dav\ColdFilePlugin;
use OCA\NcTier\Dav\ColdFileUnavailable;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Notification\UserNotices;
use OCA\NcTier\Service\ColdFileProblem;
use OCA\NcTier\Service\FileStateService;
use OCA\NcTier\Service\StoreProvider;
use OCA\NcTier\Store\StoreUnavailableException;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\BeforeZipCreatedEvent;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

/**
 * Downloading a folder as a ZIP file streams it: once the first byte is
 * sent, a cold file that cannot be read only breaks the archive. So when
 * the download contains cold files, the NAS is asked once before it starts,
 * and an unreachable NAS fails it cleanly with 503 and a message for the
 * user, like the download of a single cold file (design §10.1).
 *
 * @template-implements IEventListener<Event>
 */
class ZipDownloadListener implements IEventListener {
	public function __construct(
		private readonly FileStateService $states,
		private readonly FileIndex $index,
		private readonly ObjectRepository $objects,
		private readonly StoreProvider $stores,
		private readonly UserNotices $notices,
		private readonly IFactory $l10nFactory,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeZipCreatedEvent) {
			return;
		}
		$folder = $event->getFolder();
		if ($folder === null) {
			return;
		}
		try {
			$coldFileId = $this->states->aColdFileIn($folder, array_values(array_map('strval', $event->getFiles())));
			if ($coldFileId === null || $this->nasAnswers($coldFileId)) {
				return;
			}
		} catch (\Throwable $e) {
			// Never stop a download because of an error of this check.
			$this->logger->warning('Could not check the NAS before a ZIP download: {message}', ['app' => 'nctier', 'message' => $e->getMessage(), 'exception' => $e]);
			return;
		}
		$this->logger->info('ZIP download of {folder} refused: it holds cold files, and the cold storage cannot serve them', ['app' => 'nctier', 'folder' => $folder->getPath()]);
		$this->notices->couldNotOpen(ColdFileProblem::OFFLINE, $folder->getName(), (int)$folder->getId(), true);
		throw new ColdFileUnavailable(ColdFileProblem::OFFLINE, ColdFilePlugin::message($this->l10nFactory, $this->userSession, ColdFileProblem::OFFLINE, true));
	}

	private function nasAnswers(int $coldFileId): bool {
		if ($this->stores->isMarkedDown()) {
			return false;
		}
		$row = $this->index->get($coldFileId);
		$object = $row === null ? null : $this->objects->find($row->objectId);
		if ($object === null) {
			return true;
		}
		try {
			$this->stores->store()->stat($object->objectKey);
			return true;
		} catch (StoreUnavailableException $e) {
			$this->stores->markDown($e->getMessage());
			return false;
		} catch (\Throwable $e) {
			// Misconfigured, for example: the files could not be read either.
			$this->logger->warning('The NAS refused a check before a ZIP download: {message}', ['app' => 'nctier', 'message' => $e->getMessage()]);
			return false;
		}
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Controller;

use OCA\NcTier\AppInfo\Application;
use OCA\NcTier\Service\FileStateService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Endpoints of the "Cold storage" tab in the Files app sidebar (design
 * §8.5). Every user may ask about the files they can see; keeping a file
 * local needs the right to change it.
 */
class FilesController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IRootFolder $rootFolder,
		private readonly IUserSession $userSession,
		private readonly FileStateService $states,
		private readonly IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function state(int $fileId): JSONResponse {
		$node = $this->node($fileId);
		if ($node === null) {
			return $this->notFound();
		}
		return new JSONResponse($this->states->describe($node));
	}

	#[NoAdminRequired]
	public function setPinned(int $fileId, bool $pinned): JSONResponse {
		$node = $this->node($fileId);
		if ($node === null) {
			return $this->notFound();
		}
		if (!$this->states->canPin($node)) {
			return new JSONResponse(['errors' => [$this->l->t('You cannot change this for this file.')]], Http::STATUS_FORBIDDEN);
		}
		$this->states->setPinned($node, (string)$this->userSession->getUser()?->getUID(), $pinned);
		return new JSONResponse($this->states->describe($node));
	}

	#[NoAdminRequired]
	public function recall(int $fileId): JSONResponse {
		$node = $this->node($fileId);
		if (!$node instanceof File) {
			return $this->notFound();
		}
		$this->states->requestRecall($node);
		return new JSONResponse($this->states->describe($node));
	}

	private function notFound(): JSONResponse {
		return new JSONResponse(['errors' => [$this->l->t('This file no longer exists, or you cannot see it any more.')]], Http::STATUS_NOT_FOUND);
	}

	private function node(int $fileId): ?Node {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}
		return $this->rootFolder->getUserFolder($user->getUID())->getFirstNodeById($fileId);
	}
}

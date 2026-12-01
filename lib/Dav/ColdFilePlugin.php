<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Dav;

use OCA\DAV\Connector\Sabre\File;
use OCA\NcTier\AppInfo\Application;
use OCA\NcTier\Service\ColdFileProblem;
use OCA\NcTier\Service\TieringContext;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;

/**
 * A download of a cold file that cannot be read now (the NAS is offline, or
 * its object is missing) gets 503 with a message that says why and what to
 * do, in the user's language (design §10.1). Without this, Nextcloud answers
 * "Could not open file … file does seem to exist", and logs every such
 * download as a critical error with a stack trace. Sync clients show the
 * message next to the file.
 *
 * The NAS is asked before the download starts; the open that follows does
 * not ask it again. A HEAD request reads nothing and is left alone.
 */
class ColdFilePlugin extends ServerPlugin {
	private ?Server $server = null;

	public function __construct(
		private readonly TieringContext $tiering,
		private readonly IFactory $l10nFactory,
		private readonly IUserSession $userSession,
	) {
	}

	public function initialize(Server $server): void {
		$this->server = $server;
		// After ViewOnlyPlugin (90), which may refuse the download, and before
		// CorePlugin and ZipFolderPlugin (100), which read the files.
		$server->on('method:GET', [$this, 'beforeGet'], 95);
		// Before ExceptionLoggerPlugin (10): the reason is logged already.
		$server->on('exception', [$this, 'exception'], 5);
	}

	public function beforeGet(RequestInterface $request): void {
		if ($this->server === null || $request->getHeader('X-Sabre-Original-Method') === 'HEAD') {
			return;
		}
		try {
			$node = $this->server->tree->getNodeForPath($request->getPath());
		} catch (\Throwable) {
			// Not there, or not allowed: the request itself fails with that.
			return;
		}
		if (!$node instanceof File) {
			return;
		}
		$info = $node->getFileInfo();
		$storage = $info->getStorage();
		if (!$info->isReadable() || $storage === null) {
			return;
		}
		$problem = $this->tiering->problemOpening($storage, $info->getInternalPath(), $node->getName(), (int)$node->getId());
		if ($problem !== null) {
			throw new ColdFileUnavailable($problem, self::message($this->l10nFactory, $this->userSession, $problem, false));
		}
	}

	/**
	 * Ends the handling of an exception of this app: it is no server error,
	 * and Sabre answers with its status and message.
	 */
	public function exception(\Throwable $exception): ?bool {
		return $exception instanceof ColdFileUnavailable ? false : null;
	}

	/**
	 * The message for the user of this request, in their language.
	 */
	public static function message(IFactory $l10nFactory, IUserSession $userSession, string $problem, bool $folder): string {
		return ColdFileProblem::message($l10nFactory->get(Application::APP_ID), $problem, $userSession->isLoggedIn(), $folder);
	}
}

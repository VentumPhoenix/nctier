<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Listener;

use OCA\NcTier\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Loads the cold-storage indicator and sidebar tab into the Files app. It is
 * an init script, so that its WebDAV properties are known before the Files
 * app lists the first folder.
 *
 * @template-implements IEventListener<Event>
 */
class FilesScriptsListener implements IEventListener {
	public function handle(Event $event): void {
		// Early too: the script names its sidebar tab when it loads.
		Util::addTranslations(Application::APP_ID, null, true);
		Util::addInitScript(Application::APP_ID, 'nctier-files');
	}
}

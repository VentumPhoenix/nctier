<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Listener;

use OC\Files\Filesystem;
use OCA\NcTier\Storage\WrapperFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\BeforeFileSystemSetupEvent;

/**
 * Registers the storage wrapper before any user file system is set up, the
 * same way files_trashbin registers its wrapper.
 *
 * @template-implements IEventListener<BeforeFileSystemSetupEvent>
 */
class FilesystemSetupListener implements IEventListener {
	public function __construct(
		private readonly WrapperFactory $factory,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeFileSystemSetupEvent) {
			return;
		}
		// Re-registration under the same name is ignored by Nextcloud.
		Filesystem::addStorageWrapper(WrapperFactory::WRAPPER_NAME, [$this->factory, 'wrap'], WrapperFactory::PRIORITY);
	}
}

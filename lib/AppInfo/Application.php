<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\AppInfo;

use OCA\DAV\Events\SabrePluginAddEvent;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\Files\Event\LoadSidebar;
use OCA\Files_Trashbin\Events\NodeRestoredEvent;
use OCA\NcTier\Listener\AccessListener;
use OCA\NcTier\Listener\FileChangesListener;
use OCA\NcTier\Listener\FilesScriptsListener;
use OCA\NcTier\Listener\FilesystemSetupListener;
use OCA\NcTier\Listener\SabrePluginListener;
use OCA\NcTier\Listener\ZipDownloadListener;
use OCA\NcTier\Notification\Notifier;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\BeforeSabrePubliclyLoadedEvent;
use OCP\Files\Events\BeforeFileSystemSetupEvent;
use OCP\Files\Events\BeforeZipCreatedEvent;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeTouchedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'nctier';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(BeforeFileSystemSetupEvent::class, FilesystemSetupListener::class);
		$context->registerEventListener(BeforeNodeReadEvent::class, AccessListener::class);
		$context->registerNotifierService(Notifier::class);
		// The Files app: cold or hot, and keeping files local (design §8.5);
		// what users are told when a cold file cannot be read (§10.1).
		$context->registerEventListener(SabrePluginAddEvent::class, SabrePluginListener::class);
		$context->registerEventListener(BeforeSabrePubliclyLoadedEvent::class, SabrePluginListener::class);
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, FilesScriptsListener::class);
		$context->registerEventListener(LoadSidebar::class, FilesScriptsListener::class);
		foreach ([NodeCopiedEvent::class, NodeRenamedEvent::class, NodeRestoredEvent::class, NodeWrittenEvent::class, NodeTouchedEvent::class] as $event) {
			$context->registerEventListener($event, FileChangesListener::class);
		}
		$context->registerEventListener(BeforeZipCreatedEvent::class, ZipDownloadListener::class);
	}

	public function boot(IBootContext $context): void {
		// Nothing to do at boot: the storage wrapper is registered by
		// FilesystemSetupListener right before each file system setup.
	}
}

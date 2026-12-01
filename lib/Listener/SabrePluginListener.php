<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Listener;

use OCA\DAV\Events\SabrePluginAddEvent;
use OCA\NcTier\Dav\ColdFilePlugin;
use OCA\NcTier\Dav\FileStatePlugin;
use OCP\BeforeSabrePubliclyLoadedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Container\ContainerInterface;

/**
 * WebDAV of users (the Files app, sync clients) gets the file states and the
 * messages about cold files that cannot be read; WebDAV of public links only
 * the messages.
 *
 * @template-implements IEventListener<Event>
 */
class SabrePluginListener implements IEventListener {
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof SabrePluginAddEvent) {
			$event->getServer()->addPlugin($this->container->get(FileStatePlugin::class));
			$event->getServer()->addPlugin($this->container->get(ColdFilePlugin::class));
		} elseif ($event instanceof BeforeSabrePubliclyLoadedEvent) {
			$event->getServer()->addPlugin($this->container->get(ColdFilePlugin::class));
		}
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Listener;

use OCA\NcTier\Db\AccessRepository;
use OCA\NcTier\Service\RequestKind;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Files\File;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * Records when users read files (design §8.1). Background processes (cron,
 * occ) are ignored so that indexers and scanners never keep files hot. Writes
 * to the database at most once per file per day.
 *
 * @template-implements IEventListener<BeforeNodeReadEvent>
 */
class AccessListener implements IEventListener {
	private const THROTTLE_SECONDS = 86400;

	private ICache $cache;

	public function __construct(
		private readonly AccessRepository $access,
		private readonly RequestKind $requestKind,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('nctier-access');
	}

	public function handle(Event $event): void {
		// Background work and previews are not use of a file (design §8.1, §8.5).
		if (!$event instanceof BeforeNodeReadEvent || \OC::$CLI || $this->requestKind->isPreview()) {
			return;
		}
		try {
			$node = $event->getNode();
			if (!$node instanceof File) {
				return;
			}
			$fileId = $node->getId();
			if ($fileId <= 0 || $this->cache->get((string)$fileId) !== null) {
				return;
			}
			$this->cache->set((string)$fileId, 1, self::THROTTLE_SECONDS);
			$this->access->record($fileId, $this->time->getTime());
		} catch (\Throwable $e) {
			// Access tracking must never break a download.
			$this->logger->debug('Could not record file access', ['app' => 'nctier', 'exception' => $e]);
		}
	}
}

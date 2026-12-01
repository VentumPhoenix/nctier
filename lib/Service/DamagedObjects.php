<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\EventLog;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Placeholder\Placeholder;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Records that the store returned wrong bytes for an object, or does not
 * have it in full (design §5.5, §7.3, §10.1). The object is marked missing,
 * like one the audit cannot find: garbage collection and tiering pause,
 * administrators are told, and the audit names the files that need it
 * (§9.5).
 */
class DamagedObjects {
	public function __construct(
		private readonly ObjectRepository $objects,
		private readonly EventLog $events,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	public function report(Placeholder $placeholder, string $path, string $message): void {
		$this->logger->critical('Object {key} of {path} on the cold storage is missing or damaged ({message}). Tiering and garbage collection are paused; run occ nctier:audit.', [
			'app' => 'nctier', 'key' => $placeholder->objectKey, 'path' => $path, 'message' => $message,
		]);
		try {
			$object = $this->objects->findByKey($placeholder->storeId, $placeholder->objectKey);
			if ($object === null) {
				// Unknown to the database (lost index): the next sweep adds the
				// row and the next read reports it again.
				return;
			}
			$this->objects->markMissing($object->id);
			$this->events->add('remote-damaged', null, $object->id, ['path' => $path, 'message' => $message], $this->time->getTime());
		} catch (\Throwable $e) {
			$this->logger->error('Could not record the damaged object {key}', ['app' => 'nctier', 'key' => $placeholder->objectKey, 'exception' => $e]);
		}
	}
}

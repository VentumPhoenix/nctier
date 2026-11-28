<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Db\RunRepository;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Compares the store with the database (design §9.5). Objects that should be
 * there but are not are marked missing, which suspends garbage collection.
 * Objects the database does not know are reported, never deleted.
 */
class AuditService {
	public const KIND = 'audit';

	public function __construct(
		private readonly Settings $settings,
		private readonly StoreProvider $stores,
		private readonly StoreIdentity $identity,
		private readonly ObjectRepository $objects,
		private readonly RunRepository $runs,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	public function audit(): AuditReport {
		$storeId = $this->settings->storeId();
		if ($storeId === null) {
			return AuditReport::notRun('the store has not been initialised');
		}
		$runId = $this->runs->start(self::KIND, bin2hex(random_bytes(8)), $this->time->getTime());
		$report = new AuditReport();
		try {
			$store = $this->stores->store();
			$store->ping();
			$this->identity->assertMatches($store);

			$remote = [];
			foreach ($store->iterateObjects() as $stat) {
				$remote[$stat->key] = $stat->size;
			}
			$report->remoteObjects = count($remote);

			$justMarked = [];
			foreach ($this->objects->iterateStore($storeId, ObjectState::PRESENT) as $object) {
				$report->checked++;
				$size = $remote[$object->objectKey] ?? null;
				unset($remote[$object->objectKey]);
				if ($size === $object->size) {
					continue;
				}
				$this->objects->markMissing($object->id);
				$justMarked[$object->id] = true;
				$problem = $size === null ? 'missing' : sprintf('%d bytes instead of %d', $size, $object->size);
				$report->problems[] = $object->objectKey . ': ' . $problem;
				$this->logger->critical('Audit: remote object {key} is {problem}', ['app' => 'nctier', 'key' => $object->objectKey, 'problem' => $problem]);
			}
			foreach ($this->objects->iterateStore($storeId, ObjectState::MISSING) as $object) {
				if (isset($justMarked[$object->id])) {
					continue;
				}
				$size = $remote[$object->objectKey] ?? null;
				unset($remote[$object->objectKey]);
				if ($size === $object->size) {
					$this->objects->markFoundAgain($object->id);
					$report->foundAgain++;
				} else {
					$report->problems[] = $object->objectKey . ': still missing';
				}
			}
			foreach ($this->objects->iterateStore($storeId, ObjectState::UPLOADING) as $object) {
				unset($remote[$object->objectKey]);
			}
			$report->unknownObjects = count($remote);
			$report->unknownSample = array_slice(array_keys($remote), 0, 20);
			$this->runs->finish($runId, $report->problems === [] ? RunRepository::STATUS_COMPLETE : RunRepository::STATUS_INCOMPLETE,
				$report->toArray(), null, $this->time->getTime());
		} catch (\Throwable $e) {
			$report->problems[] = 'audit aborted: ' . $e->getMessage();
			$this->runs->finish($runId, RunRepository::STATUS_FAILED, $report->toArray(), $e->getMessage(), $this->time->getTime());
		}
		return $report;
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\BackgroundJob;

use OCA\NcTier\Db\AccessRepository;
use OCA\NcTier\Db\EventLog;
use OCA\NcTier\Db\PinRepository;
use OCA\NcTier\Db\RunRepository;
use OCA\NcTier\Service\AuditService;
use OCA\NcTier\Service\FileStateService;
use OCA\NcTier\Service\Maintenance;
use OCA\NcTier\Service\ManifestService;
use OCA\NcTier\Service\Settings;
use OCA\NcTier\Service\SweepService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Weekly sweep, garbage collection and audit; daily housekeeping
 * (design §9 and §10.2).
 */
class MaintenanceJob extends TimedJob {
	private const SWEEP_EVERY = 7 * 86400;
	private const AUDIT_EVERY = 7 * 86400;
	private const KEEP_LOG = 180 * 86400;

	public function __construct(
		ITimeFactory $time,
		private readonly Maintenance $maintenance,
		private readonly AuditService $audit,
		private readonly ManifestService $manifest,
		private readonly RunRepository $runs,
		private readonly EventLog $events,
		private readonly PinRepository $pins,
		private readonly AccessRepository $access,
		private readonly FileStateService $fileStates,
		private readonly Settings $settings,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		// Reads are recorded whether or not a store is set up.
		try {
			$this->access->deleteOrphans();
		} catch (\Throwable $e) {
			$this->logger->error('Could not forget the reads of deleted files', ['app' => 'nctier', 'exception' => $e]);
		}
		if ($this->settings->storeId() === null) {
			return;
		}
		$now = time();
		try {
			$lastSweep = $this->runs->last(SweepService::KIND, RunRepository::STATUS_COMPLETE);
			if ($lastSweep === null || $lastSweep->startedAt < $now - self::SWEEP_EVERY) {
				[$sweep, $gc] = $this->maintenance->sweepAndCollect(true, false);
				$this->settings->set('last_gc', json_encode(['at' => $now, 'sweep' => $sweep->toArray(), 'gc' => $gc?->toArray()]));
			}
			$lastAudit = $this->runs->last(AuditService::KIND);
			if ($lastAudit === null || $lastAudit->startedAt < $now - self::AUDIT_EVERY) {
				$this->audit->audit();
			}
			$this->manifest->write();
			$this->events->prune($now - self::KEEP_LOG);
			$this->runs->prune($now - self::KEEP_LOG);
		} catch (\Throwable $e) {
			$this->logger->error('Maintenance run failed', ['app' => 'nctier', 'exception' => $e]);
		}
		// Needs only the database, so it runs while the NAS is offline too.
		try {
			$this->pins->deleteOrphans();
			$this->fileStates->bringBackKeptLocal();
		} catch (\Throwable $e) {
			$this->logger->error('Housekeeping of files kept local failed', ['app' => 'nctier', 'exception' => $e]);
		}
	}
}

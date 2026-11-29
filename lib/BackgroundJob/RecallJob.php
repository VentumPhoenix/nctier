<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\BackgroundJob;

use OCA\NcTier\Db\PinRepository;
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Service\JobLock;
use OCA\NcTier\Service\Outcome;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\StoreProvider;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Brings files that users opened back to local disk, so the next access is
 * fast (design §7.3). Failed recalls are retried with a growing delay.
 */
class RecallJob extends TimedJob {
	private const BATCH = 50;
	private const MAX_ATTEMPTS = 8;
	private const MAX_RUNTIME = 600;

	public function __construct(
		ITimeFactory $time,
		private readonly RecallQueue $queue,
		private readonly RecallService $recall,
		private readonly PinRepository $pins,
		private readonly StoreProvider $stores,
		private readonly JobLock $locks,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	protected function run($argument): void {
		if ($this->stores->isMarkedDown() || !$this->locks->acquire('recall', self::MAX_RUNTIME + 60)) {
			return;
		}
		$deadline = time() + self::MAX_RUNTIME;
		try {
			foreach ($this->queue->due(time(), self::BATCH) as $fileId) {
				if (time() > $deadline || $this->stores->isMarkedDown()) {
					break;
				}
				// A file kept local by a user comes back whatever the cache budget.
				$outcome = $this->recall->recallFile($fileId, !$this->pins->keepsLocalById($fileId));
				if ($outcome->isDone() || $outcome->status === Outcome::SKIPPED) {
					$this->queue->remove($fileId);
					continue;
				}
				$attempts = $this->queue->attempts($fileId) + 1;
				if ($attempts >= self::MAX_ATTEMPTS) {
					$this->logger->warning('Giving up recalling file {id}: {reason}', ['app' => 'nctier', 'id' => $fileId, 'reason' => $outcome->reason]);
					$this->queue->remove($fileId);
					continue;
				}
				$this->queue->defer($fileId, $outcome->reason, time() + 300 * 2 ** min($attempts, 6));
			}
		} finally {
			$this->locks->release('recall');
		}
	}
}

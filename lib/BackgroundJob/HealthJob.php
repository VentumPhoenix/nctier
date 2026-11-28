<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\BackgroundJob;

use OCA\NcTier\Notification\ProblemNotifications;
use OCA\NcTier\Service\HealthService;
use OCA\NcTier\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Checks the store and the environment every five minutes and keeps the
 * administrators' notifications up to date.
 */
class HealthJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly HealthService $health,
		private readonly ProblemNotifications $notifications,
		private readonly Settings $settings,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	protected function run($argument): void {
		try {
			$problems = $this->health->problems();
			$this->settings->set('health', json_encode(['at' => time(), 'problems' => $problems]));
			$this->notifications->sync($problems);
		} catch (\Throwable $e) {
			$this->logger->error('Health check failed', ['app' => 'nctier', 'exception' => $e]);
		}
	}
}

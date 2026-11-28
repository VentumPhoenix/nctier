<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\BackgroundJob;

use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\Settings;
use OCA\NcTier\Service\TieringRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Uploads cold files and evicts settled uploads (design §10.2). Honours the
 * mode and the time window; does nothing while tiering is off.
 */
class TierJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly TieringRunner $runner,
		private readonly Settings $settings,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(900);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		if ($this->settings->mode() === Settings::MODE_OFF) {
			return;
		}
		try {
			$uploads = $this->runner->runUploads(new RunOptions());
			$evictions = $this->runner->runEvictions(new RunOptions());
			$this->settings->set('last_tier_run', json_encode([
				'at' => time(),
				'uploads' => $uploads->toArray(),
				'evictions' => $evictions->toArray(),
			]));
		} catch (\Throwable $e) {
			$this->logger->error('Tiering run failed', ['app' => 'nctier', 'exception' => $e]);
		}
	}
}

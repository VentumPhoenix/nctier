<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Service\AuditService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Audit extends Command {
	public function __construct(
		private readonly AuditService $audit,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:audit')
			->setDescription('Check that every object the database expects exists on the store with the right size');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$report = $this->audit->audit();
		if ($report->notRun !== null) {
			$output->writeln('Audit: not run (' . $report->notRun . ')');
			return 1;
		}
		$output->writeln(sprintf('Audit: %d objects on the store, %d checked, %d found again, %d unknown to the database',
			$report->remoteObjects, $report->checked, $report->foundAgain, $report->unknownObjects));
		foreach (array_slice($report->problems, 0, 20) as $problem) {
			$output->writeln('  <error>' . $problem . '</error>');
		}
		if ($report->unknownObjects > 0) {
			$output->writeln('  Unknown objects are never deleted automatically. Sample: ' . implode(', ', array_slice($report->unknownSample, 0, 5)));
		}
		return $report->problems === [] ? 0 : 1;
	}
}

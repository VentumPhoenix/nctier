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
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Audit extends Command {
	public function __construct(
		private readonly AuditService $audit,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:audit')
			->setDescription('Check that every object the database expects exists on the store with the right size')
			->addOption('forget-lost', null, InputOption::VALUE_NONE,
				'Give up on missing objects that nothing refers to any more (after the affected files were deleted and a complete sweep ran)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('forget-lost')) {
			return $this->forgetLost($output);
		}

		$report = $this->audit->audit();
		if ($report->notRun !== null) {
			$output->writeln('Audit: not run (' . $report->notRun . ')');
			return 1;
		}
		$output->writeln(sprintf('Audit: %d objects on the store, %d checked, %d found again, %d unknown to the database',
			$report->remoteObjects, $report->checked, $report->foundAgain, $report->unknownObjects));
		if ($report->contentChecked > 0) {
			$output->writeln(sprintf('  Content of %d objects hashed on the store, those checked longest ago first', $report->contentChecked));
		}
		if ($report->contentUnchecked > 0) {
			$output->writeln(sprintf('  <comment>%d objects were not hashed this time (see the log); they come first next time</comment>', $report->contentUnchecked));
		}
		foreach (array_slice($report->problems, 0, 20) as $problem) {
			$output->writeln('  <error>' . $problem . '</error>');
		}
		foreach (array_slice($report->affectedFiles, 0, 20, true) as $key => $files) {
			$output->writeln('  ' . $key . ' is needed by: ' . ($files === [] ? 'no indexed file (trash bin, versions or deleted files)' : implode(', ', $files)));
		}
		if ($report->problems !== []) {
			$output->writeln('');
			$output->writeln('Garbage collection and tiering are suspended while objects are missing. Either:');
			$output->writeln('  - restore the objects on the NAS (for example from a ZFS snapshot) and run occ nctier:audit again, or');
			$output->writeln('  - accept the loss: delete the affected files in Nextcloud (also from the trash bin), run');
			$output->writeln('    occ nctier:sweep, then occ nctier:audit --forget-lost.');
		}
		if ($report->unknownObjects > 0) {
			$output->writeln('  Unknown objects are never deleted automatically. Sample: ' . implode(', ', array_slice($report->unknownSample, 0, 5)));
		}
		return $report->problems === [] ? 0 : 1;
	}

	private function forgetLost(OutputInterface $output): int {
		$result = $this->audit->forgetLost();
		if ($result['notRun'] !== null) {
			$output->writeln('<error>Not run: ' . $result['notRun'] . '</error>');
			return 1;
		}
		foreach ($result['forgotten'] as $key) {
			$output->writeln('Forgot lost object ' . $key);
		}
		foreach ($result['kept'] as $key => $reason) {
			$output->writeln('<comment>Kept ' . $key . ': ' . $reason . '</comment>');
		}
		$output->writeln(sprintf('%d lost objects forgotten, %d still referred to', count($result['forgotten']), count($result['kept'])));
		return $result['kept'] === [] ? 0 : 1;
	}
}

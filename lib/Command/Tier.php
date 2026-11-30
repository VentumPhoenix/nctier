<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\RunReport;
use OCA\NcTier\Service\TieringRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Tier extends Command {
	public function __construct(
		private readonly TieringRunner $runner,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:tier')
			->setDescription('Upload cold files and replace settled uploads by placeholders')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report what would be tiered')
			->addOption('force', null, InputOption::VALUE_NONE, 'Run regardless of mode and time window')
			->addOption('user', null, InputOption::VALUE_REQUIRED, 'Only this user')
			->addOption('max-files', null, InputOption::VALUE_REQUIRED, 'Stop after this many files')
			->addOption('max-bytes', null, InputOption::VALUE_REQUIRED, 'Stop after uploading this many bytes')
			->addOption('uploads-only', null, InputOption::VALUE_NONE, 'Do not evict')
			->addOption('evictions-only', null, InputOption::VALUE_NONE, 'Do not upload');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$verbose = $output->isVerbose();
		$options = new RunOptions(
			(bool)$input->getOption('dry-run'),
			(bool)$input->getOption('force'),
			$input->getOption('user') === null ? null : (string)$input->getOption('user'),
			$input->getOption('max-files') === null ? null : (int)$input->getOption('max-files'),
			$input->getOption('max-bytes') === null ? null : (int)$input->getOption('max-bytes'),
			$verbose ? static function (string $line) use ($output): void {
				$output->writeln('  ' . $line);
			} : null,
		);
		$status = 0;
		try {
			if (!$input->getOption('evictions-only')) {
				$report = $this->runner->runUploads($options);
				$status |= self::print($output, $options->dryRun ? 'Dry run' : 'Uploads', $report);
			}
			if (!$input->getOption('uploads-only') && !$options->dryRun) {
				$report = $this->runner->runEvictions($options);
				$status |= self::print($output, 'Evictions', $report);
			}
		} catch (\Throwable $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}
		return $status;
	}

	public static function print(OutputInterface $output, string $title, RunReport $report): int {
		if ($report->notRun !== null) {
			$output->writeln($title . ': not run (' . $report->notRun . ')');
			return 0;
		}
		$counts = [];
		foreach ($report->counts as $status => $n) {
			$counts[] = $status . ' ' . $n;
		}
		$line = $title . ': ' . ($counts === [] ? 'nothing to do' : implode(', ', $counts));
		if ($report->bytes > 0) {
			$line .= sprintf(' (%.1f MiB)', $report->bytes / 1048576);
		}
		$output->writeln($line);
		if ($report->stopped !== null) {
			$output->writeln('  <error>Stopped: ' . $report->stopped . '</error>');
		}
		if ($report->candidates > 0) {
			$output->writeln(sprintf('  %d candidates, %.1f MiB. Largest:', $report->candidates, $report->candidateBytes / 1048576));
			foreach ($report->sample as $item) {
				$output->writeln(sprintf('    %10.1f MiB  %s', $item['size'] / 1048576, $item['path']));
			}
		}
		foreach (array_slice($report->errors, 0, 10) as $error) {
			$output->writeln('  <error>' . $error . '</error>');
		}
		return $report->errors === [] ? 0 : 1;
	}
}

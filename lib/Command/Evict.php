<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\TieringRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Evict extends Command {
	public function __construct(
		private readonly TieringRunner $runner,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:evict')
			->setDescription('Replace settled local copies by placeholders (cache TTL and budget)')
			->addOption('force', null, InputOption::VALUE_NONE, 'Run regardless of mode and time window')
			->addOption('max-files', null, InputOption::VALUE_REQUIRED, 'Stop after this many files');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$options = new RunOptions(
			false,
			(bool)$input->getOption('force'),
			null,
			$input->getOption('max-files') === null ? null : (int)$input->getOption('max-files'),
			null,
			$output->isVerbose() ? static function (string $line) use ($output): void {
				$output->writeln('  ' . $line);
			} : null,
		);
		try {
			return Tier::print($output, 'Evictions', $this->runner->runEvictions($options));
		} catch (\Throwable $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}
	}
}

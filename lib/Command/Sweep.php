<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Service\InstanceHeartbeat;
use OCA\NcTier\Service\Maintenance;
use OCA\NcTier\Service\Settings;
use OCA\NcTier\Service\StoreProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Sweep extends Command {
	public function __construct(
		private readonly Maintenance $maintenance,
		private readonly InstanceHeartbeat $heartbeat,
		private readonly StoreProvider $stores,
		private readonly Settings $settings,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:sweep')
			->setDescription('Find all placeholders and record which remote objects are in use; optionally collect garbage')
			->addOption('gc', null, InputOption::VALUE_NONE, 'Run garbage collection after a complete sweep')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'With --gc: only report what would be trashed or purged')
			->addOption('confirm-instance', null, InputOption::VALUE_NONE, 'Confirm that this is the only Nextcloud instance using the store (after a clone or database restore)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('confirm-instance')) {
			if ($this->settings->readOnlyStore()) {
				$output->writeln('<error>The store is configured read-only: this instance does not own it and writes no heartbeat.</error>');
				return 1;
			}
			$this->heartbeat->beat($this->stores->store());
			$output->writeln('Confirmed: this instance now owns the store heartbeat.');
		}
		$progress = $output->isVerbose() ? static function (string $line) use ($output): void {
			$output->writeln('  ' . $line);
		} : null;
		[$sweep, $gc] = $this->maintenance->sweepAndCollect((bool)$input->getOption('gc'), (bool)$input->getOption('dry-run'), $progress);

		if ($sweep->notRun !== null) {
			$output->writeln('Sweep: not run (' . $sweep->notRun . ')');
			return 1;
		}
		$output->writeln(sprintf('Sweep %s: %d files checked, %d placeholders (%.1f MiB), %d objects in use, %d newly unreferenced, %d stale index rows removed',
			$sweep->isComplete() ? 'complete' : 'INCOMPLETE', $sweep->filesChecked, $sweep->placeholders, $sweep->placeholderBytes / 1048576,
			$sweep->objectsSeen, $sweep->newlyUnreferenced, $sweep->staleIndexRows));
		foreach (array_slice($sweep->damaged, 0, 10) as $line) {
			$output->writeln('  <error>damaged: ' . $line . '</error>');
		}
		foreach (array_slice($sweep->errors, 0, 10) as $line) {
			$output->writeln('  <error>' . $line . '</error>');
		}
		if ($gc !== null) {
			if ($gc->notRun !== null) {
				$output->writeln('Garbage collection: not run (' . $gc->notRun . ')');
			} else {
				$output->writeln(sprintf('Garbage collection%s: %d trashed (%.1f MiB), %d purged, %d restored, %d stale uploads removed',
					$gc->dryRun ? ' (dry run)' : '', $gc->trashed, $gc->trashedBytes / 1048576, $gc->purged, $gc->restored, $gc->staleUploadsRemoved));
				foreach (array_slice($gc->errors, 0, 10) as $line) {
					$output->writeln('  <error>' . $line . '</error>');
				}
			}
		}
		return $sweep->isComplete() && ($gc === null || $gc->errors === []) ? 0 : 1;
	}
}

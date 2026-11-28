<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Service\RecallEverything;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\Settings;
use OCA\NcTier\Service\SweepService;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Recall extends Command {
	public function __construct(
		private readonly RecallService $recall,
		private readonly RecallEverything $everything,
		private readonly SweepService $sweep,
		private readonly Settings $settings,
		private readonly IRootFolder $rootFolder,
		private readonly IConfig $config,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:recall')
			->setDescription('Bring cold files back to local disk')
			->addArgument('path', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Paths like "alice/files/Photos/a.jpg"')
			->addOption('file-id', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'File ids')
			->addOption('all', null, InputOption::VALUE_NONE, 'Every cold file, also in the trash bin and versions, before removing the app. Switches tiering off.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('all')) {
			return $this->recallAll($output);
		}
		$fileIds = array_map('intval', (array)$input->getOption('file-id'));
		foreach ((array)$input->getArgument('path') as $path) {
			try {
				$node = $this->rootFolder->get('/' . ltrim((string)$path, '/'));
			} catch (NotFoundException) {
				$output->writeln('<error>Not found: ' . $path . '</error>');
				return 1;
			}
			if (!$node instanceof File) {
				$output->writeln('<error>Not a file: ' . $path . '</error>');
				return 1;
			}
			$fileIds[] = $node->getId();
		}
		if ($fileIds === []) {
			$output->writeln('Nothing to recall. Give paths, --file-id or --all.');
			return 0;
		}
		$failed = 0;
		foreach (array_unique($fileIds) as $fileId) {
			$outcome = $this->recall->recallFile($fileId, false);
			$output->writeln(sprintf('file %d: %s', $fileId, $outcome));
			if ($outcome->status === 'failed' || $outcome->status === 'busy') {
				$failed++;
			}
		}
		return $failed === 0 ? 0 : 1;
	}

	/**
	 * Everything back, then prove it: a sweep over every location where
	 * placeholders can exist must find none (design §10.5).
	 */
	private function recallAll(OutputInterface $output): int {
		[$files, $damaged] = $this->everything->findInHomes();
		$bytes = array_sum(array_map(static fn ($file): int => $file->placeholder->size, $files));
		$dataDir = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
		$free = @disk_free_space($dataDir);
		$reserve = $this->settings->minFreeBytes();
		if ($free !== false && $bytes + $reserve > $free) {
			$output->writeln(sprintf('<error>Not enough space: %.1f GiB of cold files, %.1f GiB free, %.1f GiB must stay free (min_free_mib)</error>',
				$bytes / 2 ** 30, $free / 2 ** 30, $reserve / 2 ** 30));
			return 1;
		}
		if ($this->settings->mode() !== Settings::MODE_OFF) {
			$this->settings->setMode(Settings::MODE_OFF);
			$output->writeln('Tiering is switched off, so that no file goes cold again.');
		}

		$failed = 0;
		foreach ($files as $file) {
			$error = $this->everything->recall($file);
			if ($error !== null) {
				$failed++;
				$output->writeln(sprintf('<error>%s/%s: %s</error>', $file->uid, $file->path, $error));
			}
		}
		$output->writeln(sprintf('%d of %d cold files brought back (%.1f GiB).', count($files) - $failed, count($files), $bytes / 2 ** 30));
		foreach ($damaged as $line) {
			$output->writeln('<error>Damaged placeholder, cannot be brought back: ' . $line . '</error>');
		}

		$report = $this->sweep->sweep();
		if ($report->notRun !== null) {
			$output->writeln('<error>Could not check that nothing is left: ' . $report->notRun . '. Run the command again.</error>');
			return 1;
		}
		$left = $report->placeholders + count($report->damaged);
		if ($left > 0 || !$report->isComplete()) {
			$output->writeln(sprintf('<error>%d cold files are left. Do not disable nctier until none is left.</error>', $left));
			foreach (array_merge($report->placeholderSample, $report->damaged, $report->errors) as $line) {
				$output->writeln('  ' . $line);
			}
			return 1;
		}
		$output->writeln('No cold file is left. nctier can now be disabled.');
		return $failed === 0 ? 0 : 1;
	}
}

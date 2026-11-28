<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Service\RecallService;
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
		private readonly FileIndex $index,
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
			->addOption('all', null, InputOption::VALUE_NONE, 'Every cold file (checks free space first)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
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

		if ($input->getOption('all')) {
			$stats = $this->index->statistics();
			$coldBytes = $stats[FileState::name(FileState::COLD)]['bytes'] ?? 0;
			$dataDir = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
			$free = @disk_free_space($dataDir);
			if ($free !== false && $coldBytes > $free * 0.95) {
				$output->writeln(sprintf('<error>Not enough space: %.1f GiB cold, %.1f GiB free</error>', $coldBytes / 2 ** 30, $free / 2 ** 30));
				return 1;
			}
			$after = 0;
			while ($rows = $this->index->findByState(FileState::COLD, 500, $after)) {
				foreach ($rows as $row) {
					$after = $row->fileId;
					$fileIds[] = $row->fileId;
				}
			}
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
}

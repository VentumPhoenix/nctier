<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Service\HealthService;
use OCA\NcTier\Service\Settings;
use OCA\NcTier\Service\StoreIdentity;
use OCA\NcTier\Service\StoreProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Status extends Command {
	public function __construct(
		private readonly Settings $settings,
		private readonly StoreProvider $stores,
		private readonly StoreIdentity $identity,
		private readonly FileIndex $index,
		private readonly ObjectRepository $objects,
		private readonly RecallQueue $queue,
		private readonly HealthService $health,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:status')
			->setDescription('Show the tiering configuration and state')
			->addOption('output', null, InputOption::VALUE_REQUIRED, 'plain or json', 'plain');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$status = [
			'mode' => $this->settings->mode(),
			'store' => null,
			'storeId' => $this->settings->storeId(),
			'storeReachable' => null,
			'markerOk' => null,
			'storeError' => null,
			'files' => $this->index->statistics(),
			'objects' => $this->objects->statistics($this->settings->storeId()),
			'recallQueue' => $this->queue->count(),
			// The store is probed below; the health check need not do it again.
			'problems' => $this->health->problems(false),
		];
		if ($this->stores->isConfigured()) {
			try {
				$store = $this->stores->store();
				$status['store'] = $store->describe();
				$store->ping();
				$status['storeReachable'] = true;
				$this->identity->assertMatches($store);
				$status['markerOk'] = true;
			} catch (\Throwable $e) {
				$status['storeError'] = $e->getMessage();
				$status['storeReachable'] ??= false;
				$status['markerOk'] = false;
			}
		}

		if ($input->getOption('output') === 'json') {
			$output->writeln(json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
			return 0;
		}
		$output->writeln('Mode:          ' . $status['mode']);
		$output->writeln('Store:         ' . ($status['store'] ?? 'not configured'));
		$output->writeln('Store id:      ' . ($status['storeId'] ?? 'not initialised'));
		if ($status['store'] !== null) {
			$output->writeln('Reachable:     ' . ($status['storeReachable'] ? 'yes' : 'no'));
			$output->writeln('Marker:        ' . ($status['markerOk'] ? 'ok' : 'NOT OK'));
			if ($status['storeError'] !== null) {
				$output->writeln('<error>' . $status['storeError'] . '</error>');
			}
		}
		foreach (['files' => 'Local files', 'objects' => 'Remote objects'] as $key => $label) {
			$output->writeln($label . ':');
			if ($status[$key] === []) {
				$output->writeln('  none');
			}
			foreach ($status[$key] as $state => $s) {
				$output->writeln(sprintf('  %-10s %8d  %10.1f MiB', $state, $s['count'], $s['bytes'] / 1048576));
			}
		}
		$output->writeln('Recall queue:  ' . $status['recallQueue']);
		if ($status['problems'] !== []) {
			$output->writeln('Needs attention:');
			foreach ($status['problems'] as $problem) {
				$output->writeln('  <comment>' . $problem . '</comment>');
			}
		}
		return 0;
	}
}

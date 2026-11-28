<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Service\StoreIdentity;
use OCA\NcTier\Service\StoreProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class StoreInit extends Command {
	public function __construct(
		private readonly StoreProvider $stores,
		private readonly StoreIdentity $identity,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:store:init')
			->setDescription('Initialise the configured cold storage (writes the store marker into an empty location)')
			->addOption('adopt', null, InputOption::VALUE_NONE, 'Take over a store this Nextcloud instance initialised before (e.g. after a database restore)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$storeId = $this->identity->initialize($this->stores->store(), (bool)$input->getOption('adopt'));
		} catch (\Throwable $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}
		$output->writeln('Store ready: ' . $this->stores->store()->describe() . ' (store id ' . $storeId . ')');
		return 0;
	}
}

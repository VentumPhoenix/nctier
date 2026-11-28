<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Service\Settings;
use OCA\NcTier\Service\StoreIdentity;
use OCA\NcTier\Service\StoreProvider;
use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\UploadSource;
use OCA\NcTier\Stream\ObjectReadStream;
use OCP\ITempManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class StoreTest extends Command {
	public function __construct(
		private readonly StoreProvider $stores,
		private readonly StoreIdentity $identity,
		private readonly ITempManager $tempManager,
		private readonly Settings $settings,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:store:test')
			->setDescription('Check the cold storage: reachability, marker, and a full upload/verify/read round trip');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$store = $this->stores->store();
			$output->writeln('Store: ' . $store->describe());
			$store->ping();
			$output->writeln('  reachable: yes');
			$capabilities = $store->capabilities();
			$output->writeln('  verification: ' . $capabilities->verificationMethod);
			$output->writeln('  remote hashing: ' . ($capabilities->remoteHash ? 'yes' : 'no'));
			$marker = $this->identity->readMarker($store);
			if ($marker === null) {
				$output->writeln('  marker: none (run occ nctier:store:init)');
				return 0;
			}
			$this->identity->assertMatches($store);
			$output->writeln('  marker: matches store id ' . $marker['storeId']);
			if ($this->settings->readOnlyStore()) {
				$output->writeln('  round trip: skipped, the store is configured read-only');
				$this->stores->markUp();
				return 0;
			}

			$temp = $this->tempManager->getTemporaryFile();
			$data = random_bytes(256 * 1024);
			file_put_contents($temp, $data);
			$key = ObjectPaths::newKey();
			$started = microtime(true);
			$result = $store->upload($key, new UploadSource($temp, strlen($data), ['purpose' => 'nctier:store:test']));
			try {
				$store->verify($key, $result->size, $result->sha256, $result->md5, true);
				$stream = ObjectReadStream::open($store->rangeReader($key), $result->size, $result->sha256);
				$read = stream_get_contents($stream);
				fclose($stream);
				if ($read !== $data) {
					throw new \RuntimeException('Read-back differs from the uploaded data');
				}
			} finally {
				$store->deleteUnreferenced($key);
			}
			$output->writeln(sprintf('  round trip: ok (%.2f s, verified by %s)', microtime(true) - $started, $result->verification));
			// Cold files open again right away, not only after the next health check.
			$this->stores->markUp();
			return 0;
		} catch (\Throwable $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}
	}
}

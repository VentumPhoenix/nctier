<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Service\StoreProvider;
use OCA\NcTier\Store\StoreConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class StoreConfigure extends Command {
	/** option name => [config key, description] */
	private const OPTIONS = [
		'path' => ['path', 'local: absolute directory of the store'],
		'host' => ['host', 'sftp: host name or IP'],
		'port' => ['port', 'sftp: port (default 22)'],
		'user' => ['user', 'sftp: user name'],
		'password' => ['password', 'sftp: password'],
		'private-key-file' => ['privateKey', 'sftp: file with the private key (PEM)'],
		'host-key' => ['hostKey', 'sftp: expected host key fingerprint (SHA256:…)'],
		'root' => ['root', 'sftp: directory on the server'],
		'verify' => ['verify', 'sftp: auto|remote-hash|read-back'],
		'endpoint' => ['endpoint', 's3: endpoint URL, e.g. https://nas.example:9000'],
		'region' => ['region', 's3: region (default us-east-1)'],
		'bucket' => ['bucket', 's3: bucket'],
		'prefix' => ['prefix', 's3: key prefix inside the bucket'],
		'access-key' => ['accessKey', 's3: access key'],
		'secret-key' => ['secretKey', 's3: secret key'],
		'path-style' => ['pathStyle', 's3: path-style addressing (yes/no, default yes)'],
		'verify-tls' => ['verifyTls', 's3: verify TLS certificates (yes/no, default yes)'],
		'timeout' => ['timeout', 'network timeout in seconds (default 30)'],
	];

	public function __construct(
		private readonly StoreProvider $stores,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:store:configure')
			->setDescription('Configure the cold storage (does not initialise it; see nctier:store:init)')
			->addOption('type', null, InputOption::VALUE_REQUIRED, 'local, sftp or s3')
			->addOption('keep', null, InputOption::VALUE_NONE, 'Keep options that are not given from the current configuration');
		foreach (self::OPTIONS as $name => [, $description]) {
			$this->addOption($name, null, InputOption::VALUE_REQUIRED, $description);
		}
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$type = (string)$input->getOption('type');
		$base = [];
		if ($input->getOption('keep') && $this->stores->isConfigured()) {
			$current = $this->stores->config();
			$type = $type === '' ? $current->type : $type;
			$base = $current->type === $type ? $current->options : [];
		}
		if (!in_array($type, StoreConfig::TYPES, true)) {
			$output->writeln('<error>--type must be one of: ' . implode(', ', StoreConfig::TYPES) . '</error>');
			return 1;
		}
		$options = $base;
		foreach (self::OPTIONS as $name => [$key]) {
			$value = $input->getOption($name);
			if ($value === null) {
				continue;
			}
			if ($key === 'privateKey') {
				$value = @file_get_contents((string)$value);
				if ($value === false) {
					$output->writeln('<error>Cannot read the private key file</error>');
					return 1;
				}
			}
			$options[$key] = (string)$value;
		}
		$config = new StoreConfig($type, $options);
		$this->stores->saveConfig($config);
		$output->writeln('Saved ' . $type . ' store configuration:');
		foreach ($config->redacted() as $key => $value) {
			$output->writeln(sprintf('  %-10s %s', $key, is_bool($value) ? ($value ? 'yes' : 'no') : (string)$value));
		}
		return 0;
	}
}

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
		'password' => ['password', 'sftp: password (better --password-file: see there)'],
		'password-file' => ['password', 'sftp: file with the password, - for standard input; unlike --password, it leaves the password out of the process list, the shell history and Nextcloud\'s audit log'],
		'private-key-file' => ['privateKey', 'sftp: file with the private key (PEM), - for standard input'],
		'host-key' => ['hostKey', 'sftp: expected host key fingerprint (SHA256:…)'],
		'root' => ['root', 'sftp: directory on the server'],
		'verify' => ['verify', 'sftp: auto|remote-hash|read-back'],
		'endpoint' => ['endpoint', 's3: endpoint URL, e.g. https://nas.example:9000'],
		'region' => ['region', 's3: region (default us-east-1)'],
		'bucket' => ['bucket', 's3: bucket'],
		'prefix' => ['prefix', 's3: key prefix inside the bucket'],
		'access-key' => ['accessKey', 's3: access key'],
		'secret-key' => ['secretKey', 's3: secret key (better --secret-key-file: see there)'],
		'secret-key-file' => ['secretKey', 's3: file with the secret key, - for standard input; unlike --secret-key, it leaves the key out of the process list, the shell history and Nextcloud\'s audit log'],
		'path-style' => ['pathStyle', 's3: path-style addressing (yes/no, default yes)'],
		'verify-tls' => ['verifyTls', 's3: verify TLS certificates (yes/no, default yes)'],
		'timeout' => ['timeout', 'network timeout in seconds (default 30)'],
	];
	/** Secrets given on the command line, and the options that read them from a file instead */
	private const SECRETS = ['password' => 'password-file', 'secret-key' => 'secret-key-file'];
	private const FILES = ['password-file', 'private-key-file', 'secret-key-file'];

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
		foreach (self::SECRETS as $secret => $file) {
			if ($input->getOption($secret) !== null && $input->getOption($file) !== null) {
				$output->writeln('<error>Give either --' . $secret . ' or --' . $file . '</error>');
				return 1;
			}
		}
		$options = $base;
		foreach (self::OPTIONS as $name => [$key]) {
			$value = $input->getOption($name);
			if ($value === null) {
				continue;
			}
			if (in_array($name, self::FILES, true)) {
				$value = @file_get_contents($value === '-' ? 'php://stdin' : (string)$value);
				if ($value === false) {
					$output->writeln('<error>Cannot read --' . $name . '</error>');
					return 1;
				}
				if ($key !== 'privateKey') {
					// What echo writes to a file ends in a line break, which is
					// no part of the secret.
					$value = rtrim($value, "\r\n");
				}
			} elseif (isset(self::SECRETS[$name]) && $value !== '') {
				$output->writeln('<comment>--' . $name . ' puts the secret into the process list, the shell history and Nextcloud\'s audit log; --' . self::SECRETS[$name] . ' does not</comment>');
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

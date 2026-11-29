<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Placeholder\PlaceholderFile;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;

/**
 * Checks the environment requirements (README, "Requirements").
 *
 * Each check returns 'ok', 'warning' or 'error'. Tiering refuses to start
 * while any error is present.
 */
class SelfTest {
	public function __construct(
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
		private readonly ICacheFactory $cacheFactory,
		private readonly IEncryptionManager $encryption,
	) {
	}

	/**
	 * @return list<array{check: string, status: string, message: string}>
	 */
	public function run(): array {
		$results = [];
		$add = static function (string $check, string $status, string $message) use (&$results): void {
			$results[] = ['check' => $check, 'status' => $status, 'message' => $message];
		};

		if ($this->config->getSystemValue('objectstore', null) !== null || $this->config->getSystemValue('objectstore_multibucket', null) !== null) {
			$add('storage', 'error', 'Nextcloud uses object storage as primary storage; there is no local disk to tier from.');
		} else {
			$add('storage', 'ok', 'Local data directory');
		}

		// Nextcloud's own answer: the setting is a string up to Nextcloud 31
		// and a typed boolean later, and reading it with the wrong type throws.
		$encryption = $this->encryption->isEnabled();
		$add('encryption', $encryption ? 'error' : 'ok', $encryption
			? 'Server-side encryption is enabled; nctier does not support it.'
			: 'Server-side encryption is disabled');

		[$sparseStatus, $sparseMessage] = $this->checkSparseFiles();
		$add('sparse-files', $sparseStatus, $sparseMessage);

		$cron = $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax');
		$add('background-jobs', $cron === 'cron' ? 'ok' : 'warning', $cron === 'cron'
			? 'Background jobs run via system cron'
			: 'Background jobs use "' . $cron . '"; use system cron so tiering and checks run reliably.');

		$locking = $this->config->getSystemValueBool('filelocking.enabled', true);
		$add('file-locking', $locking ? 'ok' : 'warning', $locking
			? 'File locking is enabled'
			: 'File locking is disabled; nctier then relies only on its own re-checks.');

		$distributed = $this->cacheFactory->isAvailable();
		$add('memory-cache', $distributed ? 'ok' : 'warning', $distributed
			? 'A distributed memory cache is configured'
			: 'No distributed memory cache; the offline circuit breaker and throttling work per process only.');

		return $results;
	}

	public function hasErrors(): bool {
		foreach ($this->run() as $result) {
			if ($result['status'] === 'error') {
				return true;
			}
		}
		return false;
	}

	/**
	 * Placeholders rely on sparse files; without them a placeholder would
	 * use as much space as the original.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function checkSparseFiles(): array {
		$dataDirectory = rtrim($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'), '/');
		$probe = $dataDirectory . '/.nctier-sparse-probe-' . bin2hex(random_bytes(4));
		$handle = @fopen($probe, 'xb');
		if ($handle === false) {
			return ['error', 'Cannot write a probe file into the data directory'];
		}
		try {
			ftruncate($handle, 64 * 1024 * 1024);
			fflush($handle);
		} finally {
			fclose($handle);
		}
		$allocated = $this->allocatedBytes($probe);
		@unlink($probe);
		if ($allocated === null) {
			return ['warning', 'Cannot determine whether the data directory supports sparse files'];
		}
		if ($allocated > 1024 * 1024) {
			return ['error', 'The data directory does not support sparse files; placeholders would use full space.'];
		}
		return ['ok', 'The data directory supports sparse files'];
	}

	/**
	 * Disk space a file really uses; tests replace it to stand in for a file
	 * system without sparse files.
	 */
	protected function allocatedBytes(string $path): ?int {
		return PlaceholderFile::allocatedBytes($path);
	}
}

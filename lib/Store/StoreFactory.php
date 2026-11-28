<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store;

use OCA\NcTier\Store\Local\LocalDirStore;
use OCA\NcTier\Store\S3\S3Store;
use OCA\NcTier\Store\Sftp\SftpStore;
use OCP\ICertificateManager;

/**
 * Builds a RemoteStore from a StoreConfig.
 */
class StoreFactory {
	public function __construct(
		private readonly ICertificateManager $certificateManager,
	) {
	}

	public function create(StoreConfig $config): RemoteStore {
		return match ($config->type) {
			'local' => new LocalDirStore($config->string('path')),
			'sftp' => new SftpStore(
				$config->string('host'),
				$config->int('port', 22),
				$config->string('user'),
				$config->string('password'),
				$config->string('privateKey'),
				$config->string('hostKey'),
				$config->string('root'),
				$config->string('verify', 'auto'),
				$config->int('timeout', 30),
			),
			's3' => new S3Store(
				$config->string('endpoint'),
				$config->string('region', 'us-east-1'),
				$config->string('bucket'),
				$config->string('prefix'),
				$config->string('accessKey'),
				$config->string('secretKey'),
				$config->bool('pathStyle', true),
				$config->bool('verifyTls', true),
				$this->caBundle($config),
				$config->int('timeout', 30),
			),
			default => throw new \InvalidArgumentException('Unknown store type ' . $config->type),
		};
	}

	private function caBundle(StoreConfig $config): ?string {
		if (!$config->bool('verifyTls', true)) {
			return null;
		}
		$bundle = $this->certificateManager->getAbsoluteBundlePath();
		return is_file($bundle) ? $bundle : null;
	}
}

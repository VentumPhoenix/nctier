<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCP\IConfig;

/**
 * Provides the placeholder codec with its HMAC key.
 *
 * The key is derived from Nextcloud's `secret` in config.php rather than
 * stored in the database, so placeholders stay verifiable after a database
 * restore (design §4.2).
 */
class PlaceholderProvider {
	private ?PlaceholderFile $files = null;

	public function __construct(
		private readonly IConfig $config,
	) {
	}

	public function files(): PlaceholderFile {
		if ($this->files === null) {
			$secret = $this->config->getSystemValueString('secret', '');
			if (strlen($secret) < 16) {
				throw new \RuntimeException('Nextcloud has no usable "secret" in config.php; nctier cannot sign placeholders');
			}
			$key = hash_hmac('sha256', 'nctier/placeholder-hmac/v1', $secret, true);
			$this->files = new PlaceholderFile(new PlaceholderFormat($key));
		}
		return $this->files;
	}
}

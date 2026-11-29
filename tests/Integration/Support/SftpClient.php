<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration\Support;

/**
 * A plain SFTP client to set up the test servers, with the phpseclib that
 * Nextcloud ships: version 2 up to Nextcloud 31, version 3 later.
 */
final class SftpClient {
	/**
	 * @return \phpseclib\Net\SFTP|\phpseclib3\Net\SFTP
	 */
	public static function connect(string $host, int $port): object {
		return class_exists(\phpseclib3\Net\SFTP::class)
			? new \phpseclib3\Net\SFTP($host, $port, 10)
			: new \phpseclib\Net\SFTP($host, $port, 10);
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Dav;

use OCA\NcTier\Service\ColdFileProblem;
use Sabre\DAV\Exception\ServiceUnavailable;
use Sabre\DAV\Server;

/**
 * A cold file, or a folder with cold files, that cannot be read now: 503,
 * with a message for the user (ColdFileProblem). Sync clients show the
 * message next to the file and try again later.
 */
final class ColdFileUnavailable extends ServiceUnavailable {
	public function __construct(
		private readonly string $problem,
		string $message,
	) {
		parent::__construct($message);
	}

	public function getProblem(): string {
		return $this->problem;
	}

	/**
	 * @return array<string, string>
	 */
	public function getHTTPHeaders(Server $server): array {
		// The circuit breaker lets the next request ask the NAS after a minute.
		return $this->problem === ColdFileProblem::OFFLINE ? ['Retry-After' => '60'] : [];
	}
}

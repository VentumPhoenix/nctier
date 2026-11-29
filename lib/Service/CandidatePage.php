<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

/**
 * One page of candidates, and where the next page starts.
 */
final class CandidatePage {
	/**
	 * @param list<array{fileid: int, path: string, size: int, mtime: int}> $candidates
	 * @param ?array{size: int, fileid: int} $next the last file the query read,
	 *        also when it was left out (an excluded or kept-local folder);
	 *        null when there is no further page
	 */
	public function __construct(
		public readonly array $candidates,
		public readonly ?array $next,
	) {
	}
}

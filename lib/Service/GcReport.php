<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

final class GcReport {
	public ?string $notRun = null;
	public bool $dryRun = false;
	public int $restored = 0;
	public int $trashed = 0;
	public int $trashedBytes = 0;
	public int $purged = 0;
	public int $staleUploadsRemoved = 0;
	public int $temporaryRemoved = 0;
	/** @var list<string> */
	public array $errors = [];

	public static function notRun(string $why): self {
		$report = new self();
		$report->notRun = $why;
		return $report;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return [
			'notRun' => $this->notRun,
			'dryRun' => $this->dryRun,
			'restored' => $this->restored,
			'trashed' => $this->trashed,
			'trashedBytes' => $this->trashedBytes,
			'purged' => $this->purged,
			'staleUploadsRemoved' => $this->staleUploadsRemoved,
			'temporaryRemoved' => $this->temporaryRemoved,
			'errors' => array_slice($this->errors, 0, 20),
		];
	}
}

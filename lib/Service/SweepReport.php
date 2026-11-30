<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Placeholder\Placeholder;

final class SweepReport {
	public ?string $notRun = null;
	public int $filesChecked = 0;
	public int $placeholders = 0;
	public int $placeholderBytes = 0;
	public int $foreignPlaceholders = 0;
	public int $objectsSeen = 0;
	public int $newlyUnreferenced = 0;
	public int $staleIndexRows = 0;
	public int $unverifiedIndexRows = 0;
	public int $tempFilesRemoved = 0;
	/** @var list<string> paths of the first placeholders found */
	public array $placeholderSample = [];
	/** @var list<string> */
	public array $damaged = [];
	/** @var list<string> content saved from a concurrent write that could not be put back (never removed) */
	public array $restored = [];
	/** @var list<string> */
	public array $errors = [];
	/** @var list<Placeholder> internal batch */
	public array $pending = [];

	public function __construct(
		public readonly int $runId = 0,
		public readonly int $startedAt = 0,
	) {
	}

	public static function notRun(string $why): self {
		$report = new self();
		$report->notRun = $why;
		return $report;
	}

	public function error(string $message): void {
		$this->errors[] = $message;
	}

	/**
	 * Only a complete sweep may contribute to deletion decisions.
	 */
	public function isComplete(): bool {
		return $this->notRun === null && $this->errors === [] && $this->damaged === [];
	}

	public function errorSummary(): ?string {
		$all = array_merge($this->damaged === [] ? [] : ['damaged placeholders: ' . count($this->damaged)], $this->errors);
		return $all === [] ? null : implode("\n", array_slice($all, 0, 20));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return [
			'filesChecked' => $this->filesChecked,
			'placeholders' => $this->placeholders,
			'placeholderBytes' => $this->placeholderBytes,
			'foreignPlaceholders' => $this->foreignPlaceholders,
			'objectsSeen' => $this->objectsSeen,
			'newlyUnreferenced' => $this->newlyUnreferenced,
			'staleIndexRows' => $this->staleIndexRows,
			'unverifiedIndexRows' => $this->unverifiedIndexRows,
			'tempFilesRemoved' => $this->tempFilesRemoved,
			'damaged' => array_slice($this->damaged, 0, 20),
			'restored' => array_slice($this->restored, 0, 20),
			'errors' => array_slice($this->errors, 0, 20),
		];
	}
}

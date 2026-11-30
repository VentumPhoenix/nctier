<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

final class RunReport {
	/** @var array<string, int> */
	public array $counts = [];
	public int $bytes = 0;
	/** Set when the run did not happen at all (disabled, outside window, locked). */
	public ?string $notRun = null;
	/** Why the run ended before it was through, such as the NAS going away */
	public ?string $stopped = null;
	/** @var list<string> */
	public array $errors = [];
	/** @var list<array{path: string, size: int}> dry-run sample of the largest candidates */
	public array $sample = [];
	public int $candidates = 0;
	public int $candidateBytes = 0;

	public static function notRun(string $why): self {
		$report = new self();
		$report->notRun = $why;
		return $report;
	}

	public function count(Outcome $outcome): void {
		$this->counts[$outcome->status] = ($this->counts[$outcome->status] ?? 0) + 1;
		$this->bytes += $outcome->isDone() ? $outcome->bytes : 0;
		if ($outcome->status === Outcome::FAILED) {
			$this->errors[] = $outcome->reason;
		}
	}

	public function addCandidate(string $path, int $size): void {
		$this->candidates++;
		$this->candidateBytes += $size;
		$this->sample[] = ['path' => $path, 'size' => $size];
		usort($this->sample, static fn (array $a, array $b): int => $b['size'] <=> $a['size']);
		$this->sample = array_slice($this->sample, 0, 20);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return [
			'notRun' => $this->notRun,
			'stopped' => $this->stopped,
			'counts' => $this->counts,
			'bytes' => $this->bytes,
			'candidates' => $this->candidates,
			'candidateBytes' => $this->candidateBytes,
			'errors' => array_slice($this->errors, 0, 20),
		];
	}
}

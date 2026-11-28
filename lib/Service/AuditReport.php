<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

final class AuditReport {
	public ?string $notRun = null;
	public int $remoteObjects = 0;
	public int $checked = 0;
	public int $foundAgain = 0;
	public int $unknownObjects = 0;
	/** @var list<string> */
	public array $unknownSample = [];
	/** @var list<string> */
	public array $problems = [];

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
			'remoteObjects' => $this->remoteObjects,
			'checked' => $this->checked,
			'foundAgain' => $this->foundAgain,
			'unknownObjects' => $this->unknownObjects,
			'unknownSample' => $this->unknownSample,
			'problems' => array_slice($this->problems, 0, 50),
		];
	}
}

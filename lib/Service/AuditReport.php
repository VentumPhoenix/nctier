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
	/** Objects whose content was checked too, not only their size */
	public int $contentChecked = 0;
	/** Objects whose content the store did not hash this time (checked first next time) */
	public int $contentUnchecked = 0;
	public int $foundAgain = 0;
	public int $unknownObjects = 0;
	/** @var list<string> */
	public array $unknownSample = [];
	/** @var list<string> */
	public array $problems = [];
	/** @var array<string, list<string>> missing object key => files that still refer to it */
	public array $affectedFiles = [];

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
			'contentChecked' => $this->contentChecked,
			'contentUnchecked' => $this->contentUnchecked,
			'foundAgain' => $this->foundAgain,
			'unknownObjects' => $this->unknownObjects,
			'unknownSample' => $this->unknownSample,
			'problems' => array_slice($this->problems, 0, 50),
			'affectedFiles' => array_slice($this->affectedFiles, 0, 50, true),
		];
	}
}

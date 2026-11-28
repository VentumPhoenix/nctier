<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

/**
 * Sweep followed by garbage collection, under one lease, so that no other
 * sweep or collection can interleave (design §9).
 */
class Maintenance {
	private const LEASE_TTL = 7200;

	public function __construct(
		private readonly SweepService $sweeps,
		private readonly GarbageCollector $collector,
		private readonly JobLock $locks,
	) {
	}

	/**
	 * @param null|\Closure(string): void $progress
	 * @return array{0: SweepReport, 1: GcReport|null}
	 */
	public function sweepAndCollect(bool $collect, bool $dryRun, ?\Closure $progress = null): array {
		if (!$this->locks->acquire(SweepService::LEASE, self::LEASE_TTL)) {
			return [SweepReport::notRun('another sweep or garbage collection is running'), null];
		}
		try {
			$sweep = $this->sweeps->sweep($progress, true);
			if (!$collect) {
				return [$sweep, null];
			}
			return [$sweep, $this->collector->collect($sweep, $dryRun)];
		} finally {
			$this->locks->release(SweepService::LEASE);
		}
	}
}

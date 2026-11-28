<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\LeaseRepository;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Named leases so that a job never runs twice at the same time, whether it is
 * started by cron, a background worker or occ.
 */
class JobLock {
	private string $owner;

	public function __construct(
		private readonly LeaseRepository $leases,
		private readonly ITimeFactory $time,
	) {
		$this->owner = substr((gethostname() ?: 'host') . ':' . getmypid() . ':' . bin2hex(random_bytes(4)), 0, 64);
	}

	public function acquire(string $name, int $ttl): bool {
		return $this->leases->acquire($name, $this->owner, $ttl, $this->time->getTime());
	}

	public function renew(string $name, int $ttl): bool {
		return $this->leases->renew($name, $this->owner, $ttl, $this->time->getTime());
	}

	public function release(string $name): void {
		$this->leases->release($name, $this->owner);
	}
}

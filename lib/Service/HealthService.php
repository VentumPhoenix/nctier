<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\RunRepository;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;

/**
 * Current problems, for the admin page and for notifications (design §10.1).
 */
class HealthService {
	private const STALE_SWEEP_DAYS = 14;

	public function __construct(
		private readonly Settings $settings,
		private readonly StoreProvider $stores,
		private readonly StoreIdentity $identity,
		private readonly ObjectRepository $objects,
		private readonly RunRepository $runs,
		private readonly SelfTest $selfTest,
		private readonly IConfig $config,
		private readonly ITimeFactory $time,
	) {
	}

	/**
	 * @param ?list<array{check: string, status: string, message: string}> $selfTest the result of a self-test
	 *        just run, so that the caller need not run it twice
	 * @return array<string, string> problem key => human-readable description
	 */
	public function problems(bool $probeStore = true, ?array $selfTest = null): array {
		$problems = [];
		foreach ($selfTest ?? $this->selfTest->run() as $result) {
			if ($result['status'] === 'error') {
				$problems['selftest-' . $result['check']] = $result['message'];
			}
		}
		if (!$this->stores->isConfigured()) {
			if ($this->settings->mode() !== Settings::MODE_OFF) {
				$problems['store-not-configured'] = 'Tiering is enabled but no cold storage is configured.';
			}
			return $problems;
		}
		$storeId = $this->settings->storeId();
		if ($storeId === null) {
			$problems['store-not-initialised'] = 'The cold storage has not been initialised (occ nctier:store:init).';
			return $problems;
		}

		if ($probeStore) {
			try {
				$store = $this->stores->store();
				$store->ping();
				$this->identity->assertMatches($store);
				$this->stores->markUp();
			} catch (\OCA\NcTier\Store\StoreUnavailableException $e) {
				$this->stores->markDown($e->getMessage());
				$problems['store-offline'] = 'The cold storage is not reachable: ' . $e->getMessage();
			} catch (\Throwable $e) {
				$problems['store-identity'] = 'The cold storage cannot be used: ' . $e->getMessage();
			}
		}

		$missing = $this->objects->countInState($storeId, ObjectState::MISSING);
		if ($missing > 0) {
			$problems['objects-missing'] = $missing . ' objects are missing from the cold storage. Tiering and garbage collection are paused; run occ nctier:audit to see the affected files and what to do.';
		}

		$lastSweep = $this->runs->last(SweepService::KIND);
		if ($lastSweep !== null && $lastSweep->status !== RunRepository::STATUS_COMPLETE && $lastSweep->status !== RunRepository::STATUS_RUNNING) {
			$damaged = array_values(array_filter((array)($lastSweep->stats['damaged'] ?? []), 'is_string'));
			$problems['sweep-incomplete'] = $damaged !== []
				? sprintf('The last sweep found %s damaged placeholder%s, for example %s. Garbage collection is suspended until each is repaired or deleted (also from the trash bin).',
					count($damaged) >= 20 ? 'at least 20' : (string)count($damaged), count($damaged) === 1 ? '' : 's', $damaged[0])
				: 'The last sweep was incomplete (' . ($lastSweep->error ?? 'see log') . '); garbage collection is suspended.';
		}
		if ($lastSweep !== null) {
			$restored = array_values(array_filter((array)($lastSweep->stats['restored'] ?? []), 'is_string'));
			if ($restored !== []) {
				$problems['restored-content'] = sprintf('A program wrote to %s while nctier was replacing %s. The written content was saved but could not be put back: '
					. 'it is in a hidden file next to it, for example %s. Move it into place by hand; nctier never removes it.',
					count($restored) === 1 ? 'a file' : 'files', count($restored) === 1 ? 'it' : 'them', $restored[0]);
			}
		}
		$lastComplete = $this->runs->last(SweepService::KIND, RunRepository::STATUS_COMPLETE);
		$hasColdData = $this->objects->countInState($storeId, ObjectState::PRESENT) > 0;
		if ($hasColdData && ($lastComplete === null || $lastComplete->startedAt < $this->time->getTime() - self::STALE_SWEEP_DAYS * 86400)) {
			$problems['sweep-stale'] = 'No complete sweep for more than ' . self::STALE_SWEEP_DAYS . ' days; unused remote data is not being cleaned up.';
		}

		$dataDirectory = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
		$free = @disk_free_space($dataDirectory);
		if ($free !== false && $free < $this->settings->minFreeBytes()) {
			$problems['disk-low'] = sprintf('Only %.1f GiB free on the local disk; cold files are no longer brought back.', $free / 2 ** 30);
		}
		return $problems;
	}
}

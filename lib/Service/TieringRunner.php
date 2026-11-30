<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\AccessRepository;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileRow;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Db\PinRepository;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\StoreUnavailableException;
use OCA\NcTier\Stream\Throttle;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Runs the tiering pipeline: uploads (HOT → CACHED) and evictions
 * (CACHED → COLD), each under its own lease and within its budgets.
 */
class TieringRunner {
	private const LEASE_TTL = 3600;
	private const PAGE = 200;

	/** Why the store became unreachable during the current run, if it did */
	private ?string $storeLost = null;

	public function __construct(
		private readonly Settings $settings,
		private readonly StoreProvider $stores,
		private readonly StoreIdentity $identity,
		private readonly CandidateFinder $candidates,
		private readonly FileResolver $resolver,
		private readonly UploadService $uploads,
		private readonly EvictionService $evictions,
		private readonly FileIndex $index,
		private readonly AccessRepository $access,
		private readonly ObjectRepository $objects,
		private readonly SelfTest $selfTest,
		private readonly JobLock $locks,
		private readonly PinRepository $pins,
		private readonly ITimeFactory $time,
		private readonly IConfig $config,
		private readonly LoggerInterface $logger,
	) {
	}

	public function runUploads(RunOptions $options): RunReport {
		$this->storeLost = null;
		$dryRun = $options->dryRun || $this->settings->mode() === Settings::MODE_DRY_RUN;
		$gate = $this->gate($options, $dryRun);
		if ($gate !== null) {
			return RunReport::notRun($gate);
		}
		if (!$this->locks->acquire('tier', self::LEASE_TTL)) {
			return RunReport::notRun('another tiering run is active');
		}
		$report = new RunReport();
		try {
			$opened = $dryRun ? [null, ''] : $this->openStore();
			if (is_string($opened)) {
				return RunReport::notRun($opened);
			}
			[$store, $storeId] = $opened;
			$throttle = new Throttle($this->settings->uploadLimitBytesPerSecond());
			$maxBytes = $options->maxBytes ?? $this->settings->maxBytesPerRun();
			$minSize = $this->settings->minSizeBytes();
			$previews = $this->settings->previewsBeforeTiering();
			$processed = 0;

			foreach ($this->candidates->users($options->user) as $uid => $storageId) {
				$after = null;
				do {
					$page = $this->candidates->page($storageId, $this->time->getTime(), $after, self::PAGE);
					$after = $page->next;
					foreach ($page->candidates as $candidate) {
						if ($options->maxFiles !== null && $processed >= $options->maxFiles) {
							return $report;
						}
						// A file larger than the whole budget goes on its own, at
						// the start of a run, so that it never blocks the others.
						if (!$dryRun && $report->bytes > 0 && $report->bytes + $candidate['size'] > $maxBytes) {
							$options->say('Byte budget for this run reached.');
							return $report;
						}
						$file = $this->resolver->resolve($candidate['fileid']);
						if ($file === null) {
							continue;
						}
						if ($this->candidates->recentlyAccessedOnDisk($file->physicalPath(), $this->time->getTime())) {
							continue;
						}
						$processed++;
						if ($dryRun) {
							$report->addCandidate($uid . '/' . $candidate['path'], $candidate['size']);
							continue;
						}
						$outcome = $this->safely(fn (): Outcome => $this->uploads->upload($file, $store, $storeId, $throttle, $previews, $minSize), $candidate['path']);
						$report->count($outcome);
						$options->say(sprintf('upload %s/%s: %s', $uid, $candidate['path'], $outcome));
						if ($this->storeLost !== null) {
							$report->stopped = 'cold storage became unreachable: ' . $this->storeLost;
							return $report;
						}
						$this->locks->renew('tier', self::LEASE_TTL);
					}
				} while ($after !== null);
			}
		} finally {
			$this->locks->release('tier');
		}
		return $report;
	}

	public function runEvictions(RunOptions $options): RunReport {
		$this->storeLost = null;
		if ($options->dryRun) {
			return RunReport::notRun('evictions have no dry run');
		}
		$gate = $this->gate($options, false);
		if ($gate !== null) {
			return RunReport::notRun($gate);
		}
		if (!$this->locks->acquire('evict', self::LEASE_TTL)) {
			return RunReport::notRun('another eviction run is active');
		}
		$report = new RunReport();
		try {
			$opened = $this->openStore();
			if (is_string($opened)) {
				return RunReport::notRun($opened);
			}
			[$store, $storeId] = $opened;
			$settle = $this->settings->settleSeconds();
			$deep = $store->capabilities()->remoteHash;
			$now = $this->time->getTime();
			$overBudget = $this->cachedBytes() - $this->settings->cacheBudgetBytes();
			$processed = 0;
			$evict = function (FileRow $row) use ($store, $storeId, $settle, $deep, $report, $options, &$processed, &$overBudget): bool {
				if ($options->maxFiles !== null && $processed >= $options->maxFiles) {
					return false;
				}
				$processed++;
				$outcome = $this->safely(fn (): Outcome => $this->evictions->evict($row, $store, $storeId, $settle, $deep), 'file ' . $row->fileId);
				$report->count($outcome);
				if ($outcome->isDone()) {
					$overBudget -= $row->localSize;
				}
				$options->say(sprintf('evict file %d: %s', $row->fileId, $outcome));
				if ($this->storeLost !== null) {
					$report->stopped = 'cold storage became unreachable: ' . $this->storeLost;
					return false;
				}
				$this->locks->renew('evict', self::LEASE_TTL);
				return true;
			};

			// 1. Files due by policy or by the cache TTL.
			/** @var list<array{0: FileRow, 1: int}> $kept settled files kept for now, with their last use */
			$kept = [];
			$after = 0;
			$anyPins = $this->pins->count() > 0;
			while (($rows = $this->index->findSettledCached($now - $settle, self::PAGE, $after)) !== []) {
				foreach ($rows as $row) {
					$after = $row->fileId;
					if ($anyPins && $this->pins->keepsLocalById($row->fileId)) {
						// Kept local by a user (design §8.5), whatever the budget.
						continue;
					}
					if ($this->isEvictable($row, $now)) {
						if (!$evict($row)) {
							return $report;
						}
					} elseif ($overBudget > 0) {
						$kept[] = [$row, $this->lastUse($row)];
					}
				}
			}

			// 2. Still over the cache budget: the least recently used go first.
			usort($kept, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
			foreach ($kept as [$row]) {
				if ($overBudget <= 0 || !$evict($row)) {
					break;
				}
			}
		} finally {
			$this->locks->release('evict');
		}
		return $report;
	}

	/**
	 * Uploaded files are evicted once settled unless a user read them since;
	 * recalled files after the cache TTL since their last read.
	 */
	private function lastUse(FileRow $row): int {
		return max($this->access->lastAccess($row->fileId) ?? 0, $row->cachedAt ?? 0);
	}

	private function isEvictable(FileRow $row, int $now): bool {
		$lastAccess = $this->access->lastAccess($row->fileId);
		if ($row->cachedAt === null) {
			return $lastAccess === null || $now - $lastAccess >= $this->settings->minAgeDays() * 86400;
		}
		$lastUse = max($lastAccess ?? 0, $row->cachedAt);
		return $now - $lastUse >= $this->settings->cacheTtlDays() * 86400;
	}

	private function cachedBytes(): int {
		return $this->index->statistics()[FileState::name(FileState::CACHED)]['bytes'] ?? 0;
	}

	/**
	 * The store, if files may be written to it now.
	 *
	 * @return array{0: RemoteStore, 1: string}|string the store and its id, or why it cannot be used
	 */
	private function openStore(): array|string {
		if ($this->settings->readOnlyStore()) {
			return 'the store is configured read-only';
		}
		try {
			$store = $this->stores->store();
			$store->ping();
			$storeId = $this->identity->assertMatches($store);
		} catch (StoreUnavailableException $e) {
			$this->stores->markDown($e->getMessage());
			return 'cold storage unreachable: ' . $e->getMessage();
		} catch (\Throwable $e) {
			return 'cold storage not usable: ' . $e->getMessage();
		}
		return [$store, $storeId];
	}

	private function gate(RunOptions $options, bool $dryRun): ?string {
		// A dry run changes nothing, so only real runs need the safety checks.
		// --force skips the policy (mode, time window), never the safety checks.
		if (!$dryRun) {
			$unsafe = $this->safetyProblem();
			if ($unsafe !== null) {
				return $unsafe;
			}
		}
		if ($options->force) {
			return null;
		}
		$mode = $this->settings->mode();
		if ($mode === Settings::MODE_OFF) {
			return 'tiering is switched off';
		}
		if (!$dryRun && $mode !== Settings::MODE_ACTIVE) {
			return 'tiering is in dry-run mode';
		}
		if (!$this->inWindow()) {
			return 'outside the configured time window';
		}
		return null;
	}

	/**
	 * Conditions under which no file may move to the store, whatever the mode:
	 * an unsuitable environment such as server-side encryption or a file
	 * system without sparse files (design §14), or a store that lost data it
	 * should hold (design §9.5).
	 */
	private function safetyProblem(): ?string {
		foreach ($this->selfTest->run() as $result) {
			if ($result['status'] === 'error') {
				return 'environment check failed: ' . $result['message'];
			}
		}
		$storeId = $this->settings->storeId();
		if ($storeId !== null) {
			$missing = $this->objects->countInState($storeId, ObjectState::MISSING);
			if ($missing > 0) {
				return $missing . ' objects are missing from the cold storage; tiering is paused until this is resolved (see occ nctier:audit)';
			}
		}
		return null;
	}

	private function inWindow(): bool {
		return TimeWindow::contains($this->time->getTime(), $this->config->getSystemValueString('default_timezone', 'UTC'),
			$this->settings->windowStart(), $this->settings->windowEnd());
	}

	/**
	 * @param callable(): Outcome $operation
	 */
	private function safely(callable $operation, string $what): Outcome {
		try {
			return $operation();
		} catch (StoreUnavailableException $e) {
			// The NAS went away during the run: every further file would wait
			// for the same timeout. Trip the breaker and stop the run.
			$this->storeLost = $e->getMessage();
			$this->stores->markDown($e->getMessage());
			$this->logger->warning('Cold storage became unreachable during a tiering run, which stops: {message}', ['app' => 'nctier', 'message' => $e->getMessage()]);
			return Outcome::failed('cold storage unreachable: ' . $e->getMessage());
		} catch (\Throwable $e) {
			$this->logger->error('Tiering operation failed for {what}', ['app' => 'nctier', 'what' => $what, 'exception' => $e]);
			return Outcome::failed($e->getMessage());
		}
	}
}

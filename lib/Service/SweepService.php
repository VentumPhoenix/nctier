<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\RunRepository;
use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Walks every place where placeholders can exist and records which remote
 * objects are in use (design §9.2). Placeholders are the authority for
 * references; this is the only input garbage collection trusts.
 */
class SweepService {
	public const KIND = 'sweep';
	public const LEASE = 'sweep';
	private const LEASE_TTL = 7200;
	private const BATCH = 500;
	private const TEMP_MAX_AGE = 86400;

	public function __construct(
		private readonly Settings $settings,
		private readonly PlaceholderProvider $placeholders,
		private readonly ObjectRepository $objects,
		private readonly FileIndex $index,
		private readonly FileResolver $resolver,
		private readonly RunRepository $runs,
		private readonly JobLock $locks,
		private readonly FaultInjector $faults,
		private readonly IConfig $config,
		private readonly IDBConnection $db,
		private readonly IUserManager $userManager,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param null|\Closure(string): void $progress
	 */
	public function sweep(?\Closure $progress = null, bool $lockHeld = false): SweepReport {
		$storeId = $this->settings->storeId();
		if ($storeId === null) {
			return SweepReport::notRun('the store has not been initialised');
		}
		if (!$lockHeld && !$this->locks->acquire(self::LEASE, self::LEASE_TTL)) {
			return SweepReport::notRun('another sweep or garbage collection is running');
		}
		$startedAt = $this->time->getTime();
		$runId = $this->runs->start(self::KIND, bin2hex(random_bytes(8)), $startedAt);
		$report = new SweepReport($runId, $startedAt);
		try {
			$roots = $this->roots($report);
			foreach ($roots as [$root, $isDataDirectory]) {
				$progress?->__invoke('Scanning ' . $root);
				$this->walk($root, $isDataDirectory, $storeId, $runId, $report);
			}
			$this->flush($runId, $report);
			$this->faults->point('sweep.before_cross_check');
			$this->crossCheckIndex($storeId, $runId, $report);
			if ($report->isComplete()) {
				$this->recordUnreferenced($storeId, $runId, $startedAt, $report);
			}
			$this->runs->finish($runId, $report->isComplete() ? RunRepository::STATUS_COMPLETE : RunRepository::STATUS_INCOMPLETE,
				$report->toArray(), $report->errorSummary(), $this->time->getTime());
		} catch (\Throwable $e) {
			$report->error('Sweep aborted: ' . $e->getMessage());
			$this->runs->finish($runId, RunRepository::STATUS_FAILED, $report->toArray(), $e->getMessage(), $this->time->getTime());
			$this->logger->error('Sweep failed', ['app' => 'nctier', 'exception' => $e]);
		} finally {
			if (!$lockHeld) {
				$this->locks->release(self::LEASE);
			}
		}
		if ($report->restored !== []) {
			$this->logger->critical('Sweep found {count} files of content saved from a write that could not be put back. First: {first}', [
				'app' => 'nctier', 'count' => count($report->restored), 'first' => $report->restored[0],
			]);
		}
		if ($report->damaged !== []) {
			$this->logger->critical('Sweep found {count} damaged placeholders; garbage collection stays suspended. First: {first}', [
				'app' => 'nctier', 'count' => count($report->damaged), 'first' => $report->damaged[0],
			]);
		}
		return $report;
	}

	/**
	 * Every directory tree that may contain placeholders.
	 *
	 * @return list<array{0: string, 1: bool}> path, is the data directory
	 */
	private function roots(SweepReport $report): array {
		$dataDirectory = rtrim($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'), '/');
		$candidates = [[$dataDirectory, true]];

		// Local storages outside the data directory (external storage of type
		// Local, legacy home storages).
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('storages');
		$result = $qb->executeQuery();
		$hashedIds = [];
		while (($id = $result->fetchOne()) !== false) {
			$id = (string)$id;
			if (str_starts_with($id, 'local::')) {
				$candidates[] = [rtrim(substr($id, strlen('local::')), '/'), false];
			} elseif (preg_match('/^[0-9a-f]{32}$/', $id) === 1) {
				$hashedIds[$id] = true;
			}
		}
		$result->closeCursor();

		// Home folders outside the data directory, and the hashed storage ids
		// that belong to home folders of users with very long names.
		$this->userManager->callForAllUsers(function (IUser $user) use (&$candidates, &$hashedIds): void {
			$candidates[] = [rtrim($user->getHome(), '/'), false];
			unset($hashedIds[md5('home::' . $user->getUID())]);
		});
		foreach (array_keys($hashedIds) as $hashed) {
			// A storage whose location cannot be determined might hold
			// placeholders the sweep would miss: never delete in that case.
			$report->error('Cannot determine the location of storage ' . $hashed);
		}

		$roots = [];
		foreach ($candidates as [$path, $isDataDirectory]) {
			$real = realpath($path);
			if ($real === false || !is_dir($real)) {
				continue;
			}
			$roots[$real] = $isDataDirectory || ($roots[$real] ?? false);
		}
		// Drop roots nested inside other roots.
		$paths = array_keys($roots);
		$result = [];
		foreach ($paths as $path) {
			foreach ($paths as $other) {
				if ($other !== $path && str_starts_with($path . '/', $other . '/')) {
					continue 2;
				}
			}
			$result[] = [$path, $roots[$path]];
		}
		return $result;
	}

	private function walk(string $root, bool $isDataDirectory, string $storeId, int $runId, SweepReport $report): void {
		$followSymlinks = $this->config->getSystemValueBool('localstorage.allowsymlinks', false);
		// Nextcloud's own app data (previews and the like). Only this exact
		// directory: a user may be called "appdata_something", and the home
		// of such a user must be swept like any other.
		$appData = 'appdata_' . $this->config->getSystemValueString('instanceid', '');
		$files = $this->placeholders->files();
		$visited = [];
		$stack = [$root];
		$now = $this->time->getTime();
		while ($stack !== []) {
			$dir = array_pop($stack);
			$handle = @opendir($dir);
			if ($handle === false) {
				$report->error('Cannot read directory ' . $dir);
				continue;
			}
			while (($name = readdir($handle)) !== false) {
				if ($name === '.' || $name === '..') {
					continue;
				}
				if ($isDataDirectory && $dir === $root && $name === $appData) {
					continue;
				}
				$path = $dir . '/' . $name;
				$stat = @lstat($path);
				if ($stat === false) {
					$report->error('Cannot stat ' . $path);
					continue;
				}
				$type = $stat['mode'] & 0170000;
				if ($type === 0120000) {
					if (!$followSymlinks) {
						continue;
					}
					$target = realpath($path);
					if ($target === false) {
						continue;
					}
					$targetStat = @stat($target);
					if ($targetStat === false) {
						continue;
					}
					$stat = $targetStat;
					$type = $stat['mode'] & 0170000;
					if ($type === 0040000) {
						if (!isset($visited[$target])) {
							$visited[$target] = true;
							$stack[] = $target;
						}
						continue;
					}
				}
				if ($type === 0040000) {
					$stack[] = $path;
					continue;
				}
				if ($type !== 0100000) {
					continue;
				}
				// The top level of the data directory holds Nextcloud's own files
				// (the SQLite database, logs), never a storage's files. Opening
				// the SQLite database here and closing it again would release the
				// locks this very process holds on it, and a concurrent write
				// could then corrupt it.
				if ($isDataDirectory && $dir === $root) {
					continue;
				}
				if (PlaceholderFile::isRestoreName($name)) {
					// A user's data, which only an administrator can put back.
					$report->restored[] = $path;
					continue;
				}
				if (PlaceholderFile::isTempName($name)) {
					if ((int)$stat['mtime'] < $now - self::TEMP_MAX_AGE && @unlink($path)) {
						$report->tempFilesRemoved++;
					}
					continue;
				}
				if ((int)$stat['size'] < PlaceholderFormat::MIN_FILE_SIZE) {
					continue;
				}
				$report->filesChecked++;
				try {
					$placeholder = $files->readFromPath($path);
				} catch (InvalidPlaceholderException $e) {
					$report->damaged[] = $path . ': ' . $e->getMessage();
					continue;
				} catch (\Throwable $e) {
					$report->error('Cannot read ' . $path . ': ' . $e->getMessage());
					continue;
				}
				if ($placeholder === null) {
					continue;
				}
				$report->placeholders++;
				$report->placeholderBytes += $placeholder->size;
				if (count($report->placeholderSample) < 20) {
					$report->placeholderSample[] = $path;
				}
				if ($placeholder->storeId !== $storeId) {
					$report->foreignPlaceholders++;
					continue;
				}
				$report->pending[] = $placeholder;
				if (count($report->pending) >= self::BATCH) {
					$this->flush($runId, $report);
					$this->locks->renew(self::LEASE, self::LEASE_TTL);
				}
			}
			closedir($handle);
		}
	}

	private function flush(int $runId, SweepReport $report): void {
		if ($report->pending === []) {
			return;
		}
		$unique = [];
		foreach ($report->pending as $placeholder) {
			$unique[$placeholder->storeId . ':' . $placeholder->objectKey] = $placeholder;
		}
		$this->objects->markSeen(array_values($unique), $runId, $this->time->getTime());
		$report->objectsSeen += count($unique);
		$report->pending = [];
	}

	/**
	 * Use the index as an independent second source: a COLD row whose object
	 * the sweep did not see is either stale, or points at a placeholder the
	 * sweep missed. The latter makes the sweep incomplete.
	 */
	private function crossCheckIndex(string $storeId, int $runId, SweepReport $report): void {
		$files = $this->placeholders->files();
		$after = 0;
		while (($rows = $this->index->findColdWithUnseenObject($runId, $after, self::BATCH)) !== []) {
			foreach ($rows as $row) {
				$after = $row->fileId;
				$object = $this->objects->find($row->objectId);
				if ($object === null || $object->storeId !== $storeId) {
					continue;
				}
				$file = $this->resolver->locate($row->fileId);
				if ($file === null) {
					if ($this->fileIdExists($row->fileId)) {
						// The file exists where nctier cannot read it (not a
						// Local storage); keep the row, which keeps the object
						// referenced.
						$report->unverifiedIndexRows++;
						continue;
					}
					$this->index->deleteIf($row->fileId, $row->objectId, $row->state);
					$report->staleIndexRows++;
					continue;
				}
				try {
					$placeholder = $files->readFromPath($file->physicalPath());
				} catch (InvalidPlaceholderException $e) {
					$report->damaged[] = $file->physicalPath() . ': ' . $e->getMessage();
					continue;
				}
				if ($placeholder !== null && $placeholder->objectKey === $object->objectKey) {
					$report->error('The sweep missed the placeholder ' . $file->physicalPath() . '; not all locations are covered');
					continue;
				}
				$this->index->deleteIf($row->fileId, $row->objectId, $row->state);
				$report->staleIndexRows++;
			}
		}
	}

	private function recordUnreferenced(string $storeId, int $runId, int $startedAt, SweepReport $report): void {
		$after = 0;
		while (($rows = $this->objects->findPresentUnseen($storeId, $runId, $after, self::BATCH)) !== []) {
			foreach ($rows as $object) {
				$after = $object->id;
				$hasRows = $this->index->countReferencingRows($object->id) > 0;
				if (GcPolicy::becomesUnreferenced($object, $runId, $startedAt, $hasRows)
					&& $this->objects->markUnreferenced($object->id, $runId, $startedAt)) {
					$report->newlyUnreferenced++;
				}
			}
		}
	}

	private function fileIdExists(int $fileId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('fileid')->from('filecache')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$exists = $result->fetchOne() !== false;
		$result->closeCursor();
		return $exists;
	}
}

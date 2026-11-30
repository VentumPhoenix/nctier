<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\Files_Versions\Versions\IVersionManager;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Placeholder\PlaceholderFile;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCA\NcTier\Service\Maintenance;
use OCA\NcTier\Service\PlaceholderProvider;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\TieringRunner;
use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\StoreConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;

/**
 * Model-based randomised test (design §15).
 *
 * Runs a random sequence of what users do (create, overwrite, append,
 * rename, copy, delete, restore from the trash bin, restore a version, and a
 * second user copying from a share and deleting those copies) mixed
 * with everything nctier does (tier, recall, evict, sweep and garbage
 * collection with zero retention), plus crashes at fault points, a lost
 * index and the NAS going offline. A simple model remembers what every file
 * must contain. After every step the invariants are checked:
 *
 * - every file reads back exactly the expected bytes, or fails cleanly while
 *   the NAS is offline
 * - every placeholder anywhere (files, trash bin, versions) has its object on
 *   the store, and the object is recorded as present
 * - tiering operations never change file ids, sizes, mtimes or ETags
 * - no temporary files are left behind
 *
 * A failure prints the seed: NCTIER_MODEL_SEED=<seed> dev/test-integration.sh
 * --filter ModelBasedTest replays the same sequence. NCTIER_MODEL_STEPS sets
 * the length of the run (default 150).
 */
final class ModelBasedTest extends IntegrationTestCase {
	private const DIRS = ['model', 'model/a', 'model/a/b'];
	private const NAMES = 6;
	private const MAX_FILES = 10;
	private const FAULTS = [
		'tier' => ['upload.before', 'upload.after', 'evict.temp_created', 'evict.before_rename', 'evict.after_rename'],
		'recall' => ['recall.downloaded', 'recall.after_rename'],
		'gc' => ['gc.before_trash'],
	];
	private const WEIGHTS = [
		'create' => 14, 'overwrite' => 6, 'append' => 4, 'age' => 8, 'rename' => 6, 'copy' => 6,
		'delete' => 6, 'restore' => 4, 'rollback' => 4, 'take-copy' => 4, 'drop-copy' => 2,
		'tier' => 14, 'recall' => 6, 'evict' => 4, 'gc' => 5, 'lose-index' => 1, 'nas' => 3,
	];

	private string $uid;
	private IUser $user;
	/** The owner shares the model folder with this user, who keeps copies. */
	private string $friend;
	/** @var array<string, string> path in the friend's files => expected content */
	private array $friendFiles = [];
	/** @var array<string, string> path => expected content */
	private array $files = [];
	/** @var array<string, array<string, true>> path => SHA-256 of every content the file ever had */
	private array $history = [];
	/** @var array<string, array{path: string, content: string, history: array<string, true>}> trash path => deleted file */
	private array $trash = [];
	private bool $offline = false;
	private StoreConfig $online;
	/** @var list<string> */
	private array $log = [];
	private int $placeholdersSeen = 0;

	protected function setUp(): void {
		parent::setUp();
		// The strictest garbage collection: anything unreferenced in two
		// sweeps is trashed and purged at once.
		$this->settings->set('gc_retention_days', '0');
		$this->settings->set('remote_trash_days', '0');
	}

	protected function tearDown(): void {
		$this->settings->set('cache_budget_mib', '20480');
		parent::tearDown();
	}

	public function testRandomOperationsKeepEveryInvariant(): void {
		$seed = (int)(getenv('NCTIER_MODEL_SEED') ?: random_int(1, 2 ** 31 - 1));
		$steps = (int)(getenv('NCTIER_MODEL_STEPS') ?: 150);
		mt_srand($seed);

		$this->uid = $this->createUser();
		$user = Server::get(IUserManager::class)->get($this->uid);
		self::assertNotNull($user);
		$this->user = $user;
		$this->loginAsUser($this->uid);
		foreach (self::DIRS as $dir) {
			$this->userFolder($this->uid)->newFolder($dir);
		}
		$this->friend = $this->createUser();
		// Full permissions: a copy out of a read-only share keeps the share's
		// permissions in Nextcloud, and the friend could not delete it.
		$shares = Server::get(\OCP\Share\IManager::class);
		$share = $shares->newShare();
		$share->setNode($this->userFolder($this->uid)->get('model'))->setShareType(\OCP\Share\IShare::TYPE_USER)
			->setSharedWith($this->friend)->setSharedBy($this->uid)->setPermissions(\OCP\Constants::PERMISSION_ALL);
		$shares->createShare($share);
		$this->online = $this->stores->config();

		$step = 0;
		try {
			for ($step = 1; $step <= $steps; $step++) {
				$this->randomStep();
				$this->checkInvariants();
			}
			$this->setNas(true);
			$this->log[] = 'final check with the NAS online';
			$this->checkInvariants();
			if ($this->placeholdersSeen === 0) {
				$this->makeAFileCold();
			}
		} catch (\Throwable $e) {
			$this->setNas(true);
			// What differed, for a failed comparison.
			$diff = $e instanceof \PHPUnit\Framework\ExpectationFailedException ? (string)$e->getComparisonFailure()?->getDiff() : '';
			self::fail(sprintf(
				"Seed %d, step %d: %s: %s%s\nReplay: NCTIER_MODEL_SEED=%d dev/test-integration.sh --filter ModelBasedTest\nLast steps:\n  %s\n%s",
				$seed, $step, get_class($e), $e->getMessage(), $diff, $seed, implode("\n  ", array_slice($this->log, -40)), $e->getTraceAsString(),
			));
		}
		self::assertGreaterThan(0, $this->placeholdersSeen, 'The run never produced a cold file (seed ' . $seed . ')');
	}

	private function randomStep(): void {
		$total = array_sum(self::WEIGHTS);
		$pick = mt_rand(1, $total);
		foreach (self::WEIGHTS as $operation => $weight) {
			$pick -= $weight;
			if ($pick <= 0) {
				break;
			}
		}
		match ($operation) {
			'create' => $this->create(),
			'overwrite' => $this->overwrite(),
			'append' => $this->append(),
			'age' => $this->ageOne(),
			'rename' => $this->rename(),
			'copy' => $this->copy(),
			'delete' => $this->delete(),
			'restore' => $this->restore(),
			'rollback' => $this->rollback(),
			'take-copy' => $this->takeCopy(),
			'drop-copy' => $this->dropCopy(),
			'tier' => $this->tierStep(),
			'recall' => $this->recallStep(),
			'evict' => $this->evictStep(),
			'gc' => $this->gcStep(),
			'lose-index' => $this->loseIndex(),
			'nas' => $this->setNas($this->offline),
		};
	}

	// ------------------------------------------------------------------
	// What users do. All of it works while the NAS is offline, except
	// appending to a cold file.
	// ------------------------------------------------------------------

	private function create(): void {
		$path = $this->freePath();
		if ($path === null || count($this->files) >= self::MAX_FILES) {
			$this->log[] = 'create: skipped';
			return;
		}
		$content = $this->modelContent();
		$file = $this->writeFile($this->uid, $path, $content);
		$aged = mt_rand(1, 10) <= 7;
		if ($aged) {
			$this->age($file);
		}
		$this->files[$path] = $content;
		$this->history[$path] = [hash('sha256', $content) => true];
		$this->log[] = sprintf('create %s (%d bytes%s)', $path, strlen($content), $aged ? ', aged' : '');
	}

	private function overwrite(): void {
		$path = $this->anyFile();
		if ($path === null) {
			return;
		}
		$content = $this->modelContent();
		$this->log[] = sprintf('overwrite %s (%d bytes, was %s)', $path, strlen($content), $this->describe($path));
		$this->file($this->uid, $path)->putContent($content);
		$this->files[$path] = $content;
		$this->history[$path][hash('sha256', $content)] = true;
	}

	private function append(): void {
		$path = $this->anyFile();
		if ($path === null) {
			return;
		}
		$cold = $this->isCold($path);
		$extra = random_bytes(mt_rand(1, 5000));
		$this->log[] = sprintf('append %d bytes to %s (%s)', strlen($extra), $path, $this->describe($path));
		$file = $this->file($this->uid, $path);
		$storage = $file->getStorage();
		$handle = $storage->fopen($file->getInternalPath(), 'a');
		if (!is_resource($handle)) {
			self::assertTrue($this->offline && $cold, 'Appending may only fail for a cold file while the NAS is offline');
			$this->log[] = '  failed cleanly (NAS offline)';
			return;
		}
		fwrite($handle, $extra);
		fclose($handle);
		$storage->getUpdater()->update($file->getInternalPath());
		$this->files[$path] .= $extra;
		$this->history[$path][hash('sha256', $this->files[$path])] = true;
	}

	private function ageOne(): void {
		$path = $this->anyFile();
		if ($path === null) {
			return;
		}
		$this->log[] = 'age ' . $path . ' (' . $this->describe($path) . ')';
		$this->age($this->file($this->uid, $path), mt_rand(5, 400));
	}

	private function rename(): void {
		$from = $this->anyFile();
		$to = $this->freePath();
		if ($from === null || $to === null) {
			return;
		}
		$this->log[] = sprintf('rename %s (%s) to %s', $from, $this->describe($from), $to);
		$this->file($this->uid, $from)->move($this->userFolder($this->uid)->getPath() . '/' . $to);
		$this->files[$to] = $this->files[$from];
		$this->history[$to] = $this->history[$from];
		unset($this->files[$from], $this->history[$from]);
	}

	private function copy(): void {
		$from = $this->anyFile();
		$to = $this->freePath();
		if ($from === null || $to === null || count($this->files) >= self::MAX_FILES) {
			return;
		}
		$this->log[] = sprintf('copy %s (%s) to %s', $from, $this->describe($from), $to);
		$this->file($this->uid, $from)->copy($this->userFolder($this->uid)->getPath() . '/' . $to);
		$this->files[$to] = $this->files[$from];
		// Nextcloud copies the versions along with the file.
		$this->history[$to] = $this->history[$from];
	}

	private function delete(): void {
		$path = $this->anyFile();
		if ($path === null) {
			return;
		}
		$this->log[] = sprintf('delete %s (%s) to the trash bin', $path, $this->describe($path));
		$before = array_map(static fn (ITrashItem $item): string => $item->getTrashPath(), $this->trashItems());
		// Nextcloud names trash items "<name>.d<second>" and replaces an existing
		// item of that name (Trashbin::move2trash), so a file with the same name
		// deleted in the same second would silently replace the earlier one.
		// That is Nextcloud's own behaviour; step past it.
		$taken = static fn (): bool => in_array(basename($path) . '.d' . time(), array_map(static fn (string $p): string => basename($p), $before), true);
		while ($taken()) {
			usleep(200_000);
		}
		$this->file($this->uid, $path)->delete();
		$new = array_values(array_filter($this->trashItems(), static fn (ITrashItem $item): bool => !in_array($item->getTrashPath(), $before, true)));
		self::assertCount(1, $new, 'Deleting a file must put exactly one item into the trash bin');
		self::assertSame($path, ltrim($new[0]->getOriginalLocation(), '/'));
		$this->trash[$new[0]->getTrashPath()] = ['path' => $path, 'content' => $this->files[$path], 'history' => $this->history[$path]];
		unset($this->files[$path], $this->history[$path]);
	}

	private function restore(): void {
		$candidates = array_filter($this->trash, fn (array $entry): bool => !isset($this->files[$entry['path']]));
		if ($candidates === []) {
			$this->log[] = 'restore: skipped';
			return;
		}
		$trashPath = array_keys($candidates)[mt_rand(0, count($candidates) - 1)];
		$entry = $this->trash[$trashPath];
		$this->log[] = sprintf('restore %s from the trash bin', $entry['path']);
		$items = array_values(array_filter($this->trashItems(), static fn (ITrashItem $item): bool => $item->getTrashPath() === $trashPath));
		self::assertCount(1, $items, 'The trash item for ' . $entry['path'] . ' must still exist');
		Server::get(ITrashManager::class)->restoreItem($items[0]);
		$this->files[$entry['path']] = $entry['content'];
		$this->history[$entry['path']] = $entry['history'];
		unset($this->trash[$trashPath]);
	}

	private function rollback(): void {
		$path = $this->anyFile();
		if ($path === null || $this->offline) {
			$this->log[] = 'rollback: skipped';
			return;
		}
		$manager = Server::get(IVersionManager::class);
		$file = $this->file($this->uid, $path);
		$versions = array_values(array_filter($manager->getVersionsForFile($this->user, $file),
			static fn ($version): bool => (int)$version->getRevisionId() !== $file->getMTime()));
		if ($versions === []) {
			$this->log[] = 'rollback ' . $path . ': no versions';
			return;
		}
		$version = $versions[mt_rand(0, count($versions) - 1)];
		$handle = $manager->read($version);
		self::assertIsResource($handle, 'A version must be readable while the NAS is online');
		$content = stream_get_contents($handle);
		fclose($handle);
		self::assertIsString($content);
		self::assertArrayHasKey(hash('sha256', $content), $this->history[$path], 'A version must hold content this file really had');
		$this->log[] = sprintf('rollback %s (%s) to version %s (%d bytes)', $path, $this->describe($path), $version->getRevisionId(), strlen($content));
		$manager->rollback($version);
		$this->files[$path] = $content;
	}

	/**
	 * The friend copies a file from the shared folder into their own files.
	 * A cold file arrives as a placeholder that needs the owner's object.
	 */
	private function takeCopy(): void {
		$path = $this->anyFile();
		if ($path === null || count($this->friendFiles) >= self::MAX_FILES) {
			return;
		}
		$target = 'kept/' . bin2hex(random_bytes(3)) . '.jpg';
		$this->log[] = sprintf('friend copies %s (%s) to %s', $path, $this->describe($path), $target);
		$this->loginAsUser($this->friend);
		try {
			if (!$this->userFolder($this->friend)->nodeExists('kept')) {
				$this->userFolder($this->friend)->newFolder('kept');
			}
			$this->file($this->friend, $path)->copy($this->userFolder($this->friend)->getPath() . '/' . $target);
		} finally {
			$this->loginAsUser($this->uid);
		}
		$this->friendFiles[$target] = $this->files[$path];
	}

	/**
	 * The friend deletes one of their copies for good.
	 */
	private function dropCopy(): void {
		if ($this->friendFiles === []) {
			$this->log[] = 'friend drops a copy: none';
			return;
		}
		$paths = array_keys($this->friendFiles);
		$path = $paths[mt_rand(0, count($paths) - 1)];
		$this->log[] = 'friend deletes ' . $path . ' for good';
		$this->loginAsUser($this->friend);
		try {
			$this->deletePermanently($this->friend, $path);
		} finally {
			$this->loginAsUser($this->uid);
		}
		unset($this->friendFiles[$path]);
	}

	// ------------------------------------------------------------------
	// What nctier does, sometimes with a crash at a fault point.
	// ------------------------------------------------------------------

	private function tierStep(): void {
		$this->runTiering($this->maybeFault('tier'));
	}

	private function runTiering(?string $fault): void {
		$this->log[] = 'tier' . $this->conditions($fault);
		$this->withUnchangedMetadata(function () use ($fault): void {
			$runner = Server::get(TieringRunner::class);
			try {
				$uploads = $runner->runUploads(new RunOptions(false, true));
				$evictions = $runner->runEvictions(new RunOptions(false, true));
			} catch (\Throwable $e) {
				self::assertTrue($this->offline, 'Tiering may only throw while the NAS is offline: ' . $e->getMessage());
				$this->log[] = '  failed cleanly (NAS offline)';
				return;
			}
			$this->log[] = sprintf('  uploads %s, evictions %s', json_encode($uploads->counts), json_encode($evictions->counts));
			if ($fault === null && !$this->offline) {
				self::assertNull($uploads->notRun, (string)$uploads->notRun);
				self::assertSame([], $uploads->errors, 'Upload errors');
				self::assertSame([], $evictions->errors, 'Eviction errors');
			}
		});
	}

	/**
	 * A run with the NAS offline whenever a file was old enough moves nothing
	 * and proves nothing about cold files. It ends with one file made cold,
	 * with the NAS online and no fault, and every invariant checked again:
	 * if tiering did not work at all, no run would pass.
	 */
	private function makeAFileCold(): void {
		$path = 'model/cold.jpg';
		$content = self::randomContent(100_000);
		$this->age($this->writeFile($this->uid, $path, $content));
		$this->files[$path] = $content;
		$this->history[$path] = [hash('sha256', $content) => true];
		$this->log[] = sprintf('create %s (%d bytes, aged), as no file went cold in the run', $path, strlen($content));
		$this->runTiering(null);
		$this->checkInvariants();
	}

	private function recallStep(): void {
		$cold = array_values(array_filter(array_keys($this->files), fn (string $path): bool => $this->isCold($path)));
		if ($cold === []) {
			$this->log[] = 'recall: no cold file';
			return;
		}
		$path = $cold[mt_rand(0, count($cold) - 1)];
		$fault = $this->maybeFault('recall');
		$this->log[] = 'recall ' . $path . $this->conditions($fault);
		$this->withUnchangedMetadata(function () use ($path, $fault): void {
			$outcome = Server::get(RecallService::class)->recallFile($this->file($this->uid, $path)->getId(), false);
			$this->log[] = '  ' . $outcome;
			if ($fault === null && !$this->offline) {
				self::assertTrue($outcome->isDone(), (string)$outcome);
			}
		});
	}

	private function evictStep(): void {
		$fault = $this->maybeFault('tier');
		$this->log[] = 'evict all local copies (cache budget 0)' . $this->conditions($fault);
		$this->settings->set('cache_budget_mib', '0');
		try {
			$this->withUnchangedMetadata(function () use ($fault): void {
				try {
					$report = Server::get(TieringRunner::class)->runEvictions(new RunOptions(false, true));
				} catch (\Throwable $e) {
					self::assertTrue($this->offline, 'Eviction may only throw while the NAS is offline: ' . $e->getMessage());
					return;
				}
				$this->log[] = '  ' . json_encode($report->counts);
				if ($fault === null && !$this->offline) {
					self::assertSame([], $report->errors, 'Eviction errors');
				}
			});
		} finally {
			$this->settings->set('cache_budget_mib', '20480');
		}
	}

	private function gcStep(): void {
		$fault = $this->maybeFault('gc');
		$this->log[] = 'sweep and garbage collection' . $this->conditions($fault);
		// The deletion rules need two sweeps in different seconds.
		usleep(1_100_000);
		$this->withUnchangedMetadata(function () use ($fault): void {
			[$sweep, $gc] = Server::get(Maintenance::class)->sweepAndCollect(true, false);
			$this->log[] = sprintf('  sweep %s, gc %s', $sweep->isComplete() ? 'complete' : 'incomplete: ' . $sweep->errorSummary(),
				$gc === null ? '-' : json_encode(['notRun' => $gc->notRun, 'trashed' => $gc->trashed, 'purged' => $gc->purged, 'errors' => $gc->errors]));
			if (!$this->offline) {
				self::assertTrue($sweep->isComplete(), 'Sweep incomplete: ' . $sweep->errorSummary());
				if ($fault === null) {
					self::assertSame([], $gc?->errors ?? [], 'Garbage collection errors');
				}
			}
		});
	}

	private function loseIndex(): void {
		$this->log[] = 'lose the file index (database restored from an old backup)';
		Server::get(IDBConnection::class)->getQueryBuilder()->delete('nctier_files')->executeStatement();
	}

	private function setNas(bool $online): void {
		if ($online === !$this->offline) {
			return;
		}
		$this->log[] = $online ? 'NAS comes back' : 'NAS goes offline';
		$this->offline = !$online;
		$this->stores->saveConfig($online ? $this->online : new StoreConfig('local', ['path' => '/srv/nas/offline-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();
	}

	// ------------------------------------------------------------------
	// Invariants
	// ------------------------------------------------------------------

	private function checkInvariants(): void {
		$listed = $this->listFiles($this->userFolder($this->uid)->get('model'));
		$expected = array_keys($this->files);
		sort($listed);
		sort($expected);
		self::assertSame($expected, $listed, 'The folder must contain exactly the expected files');

		foreach ($this->files as $path => $content) {
			$file = $this->file($this->uid, $path);
			self::assertSame(strlen($content), $file->getSize(), 'Size of ' . $path);
			self::assertSame(strlen($content), filesize($this->physicalPath($file)), 'Size on disk of ' . $path);
			try {
				$read = $file->getContent();
			} catch (\Throwable $e) {
				self::assertTrue($this->offline && $this->isCold($path), 'Only cold files may fail to read, and only while the NAS is offline: ' . $path . ': ' . $e->getMessage());
				continue;
			}
			self::assertTrue($read === $content, 'Content of ' . $path . ' (' . $this->describe($path) . ') differs from the model');
		}

		foreach ($this->friendFiles as $path => $content) {
			$file = $this->file($this->friend, $path);
			try {
				$read = $file->getContent();
			} catch (\Throwable $e) {
				self::assertTrue($this->offline && $this->placeholderOf($file) !== null, 'Only cold copies may fail to read, and only while the NAS is offline: ' . $path . ': ' . $e->getMessage());
				continue;
			}
			self::assertTrue($read === $content, 'Content of the friend\'s ' . $path . ' differs from the model');
		}

		// Every placeholder anywhere has its object on the store.
		foreach ([$this->uid, $this->friend] as $owner) {
			$this->checkPlaceholdersOf($owner);
		}
	}

	private function checkPlaceholdersOf(string $owner): void {
		$placeholders = Server::get(PlaceholderProvider::class)->files();
		$objects = Server::get(ObjectRepository::class);
		$userDir = rtrim(Server::get(IConfig::class)->getSystemValueString('datadirectory'), '/') . '/' . $owner;
		if (!is_dir($userDir)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($userDir, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $entry) {
			/** @var \SplFileInfo $entry */
			self::assertFalse(PlaceholderFile::isTempName($entry->getFilename()), 'Temporary file left behind: ' . $entry->getPathname());
			if (!$entry->isFile() || $entry->getSize() < PlaceholderFormat::MIN_FILE_SIZE) {
				continue;
			}
			$placeholder = $placeholders->readFromPath($entry->getPathname());
			if ($placeholder === null) {
				continue;
			}
			$this->placeholdersSeen++;
			$where = $owner . '/' . substr($entry->getPathname(), strlen($userDir) + 1);
			$object = $this->storeDir . '/' . ObjectPaths::object($placeholder->objectKey);
			self::assertFileExists($object, 'The object of placeholder ' . $where . ' is gone from the store');
			self::assertSame($placeholder->size, filesize($object), 'Object size of ' . $where);
			$row = $objects->findByKey($placeholder->storeId, $placeholder->objectKey);
			self::assertNotNull($row, 'No object row for placeholder ' . $where);
			self::assertSame(ObjectState::name(ObjectState::PRESENT), ObjectState::name($row->state), 'Object of placeholder ' . $where);
		}
	}

	/**
	 * Tiering, recall, eviction and garbage collection must never change
	 * what Nextcloud and clients see (P6), even when they crash.
	 */
	private function withUnchangedMetadata(\Closure $operation): void {
		$before = $this->metadata();
		try {
			$operation();
		} finally {
			$this->injectFault('');
		}
		self::assertSame($before, $this->metadata(), 'A tiering operation changed file metadata');
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function metadata(): array {
		$entries = [];
		foreach (array_keys($this->files) as $path) {
			$entries[$path] = $this->cacheEntry($this->file($this->uid, $path));
		}
		return $entries;
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	private function modelContent(): string {
		// Mostly files that can be tiered, around the minimum size; some that are too small.
		return random_bytes(mt_rand(1, 10) === 1 ? mt_rand(1, 60_000) : mt_rand(64 * 1024, 256 * 1024));
	}

	private function maybeFault(string $kind): ?string {
		if (mt_rand(1, 100) > 15) {
			return null;
		}
		$points = self::FAULTS[$kind];
		$point = $points[mt_rand(0, count($points) - 1)];
		$this->injectFault($point);
		return $point;
	}

	private function conditions(?string $fault): string {
		$notes = [];
		if ($fault !== null) {
			$notes[] = 'crash at ' . $fault;
		}
		if ($this->offline) {
			$notes[] = 'NAS offline';
		}
		return $notes === [] ? '' : ' (' . implode(', ', $notes) . ')';
	}

	private function anyFile(): ?string {
		if ($this->files === []) {
			$this->log[] = 'skipped: no files';
			return null;
		}
		$paths = array_keys($this->files);
		return $paths[mt_rand(0, count($paths) - 1)];
	}

	private function freePath(): ?string {
		for ($attempt = 0; $attempt < 20; $attempt++) {
			$path = self::DIRS[mt_rand(0, count(self::DIRS) - 1)] . '/f' . mt_rand(1, self::NAMES) . '.jpg';
			if (!isset($this->files[$path])) {
				return $path;
			}
		}
		return null;
	}

	private function isCold(string $path): bool {
		return $this->placeholderOf($this->file($this->uid, $path)) !== null;
	}

	private function describe(string $path): string {
		return $this->isCold($path) ? 'cold' : 'local';
	}

	/**
	 * @return list<ITrashItem>
	 */
	private function trashItems(): array {
		return Server::get(ITrashManager::class)->listTrashRoot($this->user);
	}

	/**
	 * @return list<string> paths relative to the user's files
	 */
	private function listFiles(Folder $folder): array {
		$paths = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof Folder) {
				array_push($paths, ...$this->listFiles($node));
			} elseif ($node instanceof File) {
				$paths[] = ltrim($this->userFolder($this->uid)->getRelativePath($node->getPath()) ?? '', '/');
			}
		}
		return $paths;
	}
}

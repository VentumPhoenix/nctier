<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\AppInfo\Application;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectRow;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Service\GcReport;
use OCA\NcTier\Service\Maintenance;
use OCA\NcTier\Service\PlaceholderProvider;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\Settings;
use OCA\NcTier\Service\StoreIdentity;
use OCA\NcTier\Service\StoreProvider;
use OCA\NcTier\Service\SweepReport;
use OCA\NcTier\Service\TieringRunner;
use OCA\NcTier\Storage\TieringWrapper;
use OCA\NcTier\Store\StoreConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Base class for tests against a real Nextcloud instance. Every test gets
 * fresh users and a fresh local-directory store under /srv/nas.
 */
abstract class IntegrationTestCase extends TestCase {
	protected const SETTINGS = [
		'mode' => 'active',
		'mimetypes' => 'image/*,video/*',
		'min_size_kib' => '64',
		'min_age_days' => '1',
		'settle_seconds' => '0',
		'window_start' => '',
		'window_end' => '',
		'previews_before_tiering' => 'no',
		'use_fs_atime' => 'no',
		'min_free_mib' => '0',
		'recall_on_access' => 'yes',
		'cache_budget_mib' => '20480',
		'cache_ttl_days' => '30',
		'fault_points' => '',
		'read_only_store' => 'no',
		'never_delete' => 'no',
	];

	protected Settings $settings;
	protected StoreProvider $stores;
	protected string $storeDir;
	/** @var list<string> */
	private array $users = [];
	/** @var array<string, string> */
	private array $passwords = [];
	/** Seconds web requests keep app config (0: not cached across requests). */
	private static ?int $appConfigTtl = null;
	private static ?string $settingsSeenByTheWebServer = null;

	protected function setUp(): void {
		parent::setUp();
		$this->settings = Server::get(Settings::class);
		$this->stores = Server::get(StoreProvider::class);
		foreach (self::SETTINGS as $key => $value) {
			$this->settings->set($key, $value);
		}
		$this->storeDir = '/srv/nas/it-' . bin2hex(random_bytes(5));
		$this->useLocalStore($this->storeDir);
		$this->nasCanBeReached();
	}

	protected function tearDown(): void {
		$this->settings->set('fault_points', '');
		\OCA\NcTier\Service\FaultInjector::clearHooks();
		$this->nasCanBeReached();
		$this->logout();
		foreach ($this->users as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		$this->users = [];
		$this->passwords = [];
		self::removeTree($this->storeDir);
		parent::tearDown();
	}

	/**
	 * Close the breaker, and end an outage that the web server or another
	 * process recorded: this process keeps the app config it has read, which
	 * a process of its own, like the next cron run, would read afresh.
	 */
	protected function nasCanBeReached(): void {
		Server::get(IAppConfig::class)->clearCache();
		$this->stores->markUp();
	}

	/**
	 * Where Nextcloud's log ends now: pass it to loggedSince().
	 */
	protected function logEnd(): int {
		clearstatcache();
		$size = @filesize(self::logFile());
		return $size === false ? 0 : $size;
	}

	/**
	 * What Nextcloud logged after $from (logEnd()), by any process.
	 *
	 * @return list<array<string, mixed>>
	 */
	protected function loggedSince(int $from): array {
		$handle = @fopen(self::logFile(), 'rb');
		if ($handle === false) {
			self::fail('Cannot read the log ' . self::logFile());
		}
		fseek($handle, $from);
		$entries = [];
		while (($line = fgets($handle)) !== false) {
			$entry = json_decode($line, true);
			if (is_array($entry)) {
				$entries[] = $entry;
			}
		}
		fclose($handle);
		return $entries;
	}

	private static function logFile(): string {
		$config = Server::get(IConfig::class);
		return $config->getSystemValueString('logfile', $config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data') . '/nextcloud.log');
	}

	protected function useLocalStore(string $dir): void {
		if (!is_dir($dir)) {
			mkdir($dir, 0770, true);
		}
		$this->stores->saveConfig(new StoreConfig('local', ['path' => $dir]));
		$this->settings->setStoreId(null);
		Server::get(StoreIdentity::class)->initialize($this->stores->store());
	}

	protected function createUser(string $prefix = 'nct'): string {
		$uid = $prefix . bin2hex(random_bytes(4));
		$password = 'Pw-' . bin2hex(random_bytes(12)) . '-x9!';
		Server::get(IUserManager::class)->createUser($uid, $password);
		$this->users[] = $uid;
		$this->passwords[$uid] = $password;
		return $uid;
	}

	protected function password(string $uid): string {
		return $this->passwords[$uid];
	}

	protected function userFolder(string $uid): Folder {
		return Server::get(IRootFolder::class)->getUserFolder($uid);
	}

	/**
	 * Make $uid the current user, so that file hooks (versions, trash bin)
	 * fire for their files the way they do in a web request.
	 */
	protected function loginAsUser(string $uid): void {
		$this->logout();
		$user = Server::get(IUserManager::class)->get($uid);
		self::assertNotNull($user, $uid);
		Server::get(IUserSession::class)->setUser($user);
		\OC_Util::setupFS($uid);
		$this->userFolder($uid);
	}

	/**
	 * No user, as in cron. (A user with an empty id, which the old
	 * \OC_User::setUserId('') leaves in newer Nextcloud releases, makes
	 * apps such as files_lock look for that user's files.)
	 */
	protected function logout(): void {
		\OC_Util::tearDownFS();
		Server::get(IUserSession::class)->setUser(null);
		\OC\Files\Filesystem::tearDown();
	}

	/**
	 * Path of a placeholder's object in the local test store.
	 */
	protected function objectPath(Placeholder $placeholder): string {
		return $this->objectPathOfKey($placeholder->objectKey);
	}

	protected function objectPathOfKey(string $key): string {
		return $this->storeDir . '/' . \OCA\NcTier\Store\ObjectPaths::object($key);
	}

	/**
	 * The object the index currently assigns to a file (cached or cold).
	 */
	protected function objectOfFile(int $fileId): ObjectRow {
		$row = Server::get(FileIndex::class)->get($fileId);
		self::assertNotNull($row, 'File ' . $fileId . ' has no index row');
		$object = Server::get(ObjectRepository::class)->find($row->objectId);
		self::assertNotNull($object);
		return $object;
	}

	/**
	 * One sweep followed by garbage collection, the way MaintenanceJob runs
	 * them.
	 *
	 * @return array{0: SweepReport, 1: GcReport}
	 */
	protected function sweepAndCollect(): array {
		// Timestamps have one-second resolution, and the rules deliberately
		// treat "same second" as "cannot tell which came first" (keep).
		usleep(1_100_000);
		[$sweep, $gc] = Server::get(Maintenance::class)->sweepAndCollect(true, false);
		self::assertNull($sweep->notRun, (string)$sweep->notRun);
		self::assertNotNull($gc);
		self::assertSame([], $gc->errors, 'Garbage collection errors');
		return [$sweep, $gc];
	}

	protected function uploadOnly(): void {
		$report = Server::get(TieringRunner::class)->runUploads(new RunOptions(false, true));
		self::assertNull($report->notRun, 'Uploads did not run: ' . $report->notRun);
		self::assertSame([], $report->errors, 'Upload errors');
	}

	protected function evictOnly(): \OCA\NcTier\Service\RunReport {
		$report = Server::get(TieringRunner::class)->runEvictions(new RunOptions(false, true));
		self::assertNull($report->notRun, 'Evictions did not run: ' . $report->notRun);
		return $report;
	}

	/**
	 * Run a background job now, as cron would.
	 *
	 * @param class-string<\OCP\BackgroundJob\IJob> $class
	 */
	protected function runJob(string $class): void {
		$job = Server::get($class);
		// Protected methods are invocable through reflection since PHP 8.1.
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	/**
	 * Run occ in its own process, like an administrator would.
	 */
	protected function occ(string ...$arguments): string {
		$command = 'php ' . escapeshellarg(\OC::$SERVERROOT . '/occ') . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
		exec($command, $output, $code);
		self::assertSame(0, $code, implode("\n", $output));
		return implode("\n", $output);
	}

	protected function injectFault(string $points): void {
		$this->settings->set('fault_points', $points);
	}

	/**
	 * No temporary nctier files may be left behind in a directory.
	 */
	protected function assertNoTempFiles(string $directory): void {
		$leftovers = array_filter(scandir($directory) ?: [], static fn (string $n): bool => \OCA\NcTier\Placeholder\PlaceholderFile::isTempName($n));
		self::assertSame([], array_values($leftovers), 'Temporary files left behind in ' . $directory);
	}

	protected function writeFile(string $uid, string $path, string $content): File {
		$folder = $this->userFolder($uid);
		$dir = dirname($path);
		if ($dir !== '.' && $dir !== '/' && !$folder->nodeExists($dir)) {
			$folder->newFolder($dir);
		}
		$file = $folder->newFile($path, $content);
		self::assertInstanceOf(File::class, $file);
		return $file;
	}

	protected function file(string $uid, string $path): File {
		$node = $this->userFolder($uid)->get($path);
		self::assertInstanceOf(File::class, $node);
		return $node;
	}

	/**
	 * Make a file look old: mtime, atime, upload time and last recorded
	 * access (an upload over WebDAV counts as an access).
	 */
	protected function age(File $file, int $days = 10): void {
		$time = time() - $days * 86400;
		$file->touch($time);
		$physical = $this->physicalPath($file);
		touch($physical, $time, $time);
		Server::get(\OCA\NcTier\Db\AccessRepository::class)->record($file->getId(), $time);
		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('filecache_extended')
			->set('upload_time', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($file->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	protected function wrapper(File $file): TieringWrapper {
		$wrapper = $file->getStorage()->getInstanceOfStorage(TieringWrapper::class);
		self::assertInstanceOf(TieringWrapper::class, $wrapper, 'The home storage must be wrapped by nctier');
		return $wrapper;
	}

	protected function physicalPath(File $file): string {
		return $this->wrapper($file)->physicalPath($file->getInternalPath());
	}

	protected function placeholderOf(File $file): ?Placeholder {
		return Server::get(PlaceholderProvider::class)->files()->readFromPath($this->physicalPath($file));
	}

	protected function assertPlaceholder(File $file): Placeholder {
		$placeholder = $this->placeholderOf($file);
		self::assertNotNull($placeholder, $file->getPath() . ' should be a placeholder');
		return $placeholder;
	}

	protected function assertNotPlaceholder(File $file): void {
		self::assertNull($this->placeholderOf($file), $file->getPath() . ' should hold real content');
	}

	/**
	 * Upload and evict everything that is eligible.
	 */
	protected function tier(): void {
		$runner = Server::get(TieringRunner::class);
		$uploads = $runner->runUploads(new RunOptions(false, true));
		self::assertNull($uploads->notRun, 'Uploads did not run: ' . $uploads->notRun);
		self::assertSame([], $uploads->errors, 'Upload errors');
		$evictions = $runner->runEvictions(new RunOptions(false, true));
		self::assertNull($evictions->notRun, 'Evictions did not run: ' . $evictions->notRun);
		self::assertSame([], $evictions->errors, 'Eviction errors');
	}

	protected function coldFile(string $uid, string $path, ?string $content = null): Placeholder {
		$file = $this->writeFile($uid, $path, $content ?? self::randomContent(150_000));
		$this->age($file);
		$this->tier();
		return $this->assertPlaceholder($this->file($uid, $path));
	}

	/**
	 * Delete a file and remove exactly that item from the trash bin.
	 */
	protected function deletePermanently(string $uid, string $path): void {
		$this->loginAsUser($uid);
		$this->file($uid, $path)->delete();
		$user = Server::get(\OCP\IUserManager::class)->get($uid);
		$trash = Server::get(\OCA\Files_Trashbin\Trash\ITrashManager::class);
		$items = array_values(array_filter($trash->listTrashRoot($user), static fn ($item): bool => $item->getName() === basename($path)));
		self::assertCount(1, $items, 'Expected exactly one trash item for ' . $path);
		$this->removeFromTrash($items[0]);
		self::assertFalse($this->userFolder($uid)->nodeExists($path));
	}

	/**
	 * Remove an item from the trash bin for good, as the Files app does.
	 *
	 * Nextcloud's development branch (36) looks for the old versions of a
	 * trash item in files_trashbin/files_trashbin/versions since
	 * nextcloud/server#54278, so removing an item with versions fails there.
	 * For exactly that error the versions are removed first, as a working
	 * Nextcloud does, and a warning names the bug.
	 */
	protected function removeFromTrash(\OCA\Files_Trashbin\Trash\ITrashItem $item): void {
		$trash = Server::get(\OCA\Files_Trashbin\Trash\ITrashManager::class);
		try {
			$trash->removeItem($item);
			return;
		} catch (\OCP\Files\NotFoundException $e) {
			if (!str_contains($e->getMessage(), '/files_trashbin/files_trashbin/versions/')) {
				throw $e;
			}
			self::warnOnce('Nextcloud cannot remove trash items with old versions: it looks for them in files_trashbin/files_trashbin/versions '
				. '(since nextcloud/server#54278). The tests remove the versions first.');
		}
		$versions = Server::get(IRootFolder::class)->getUserFolder($item->getUser()->getUID())->getParent()->get('files_trashbin/versions');
		self::assertInstanceOf(Folder::class, $versions);
		$pattern = '/^' . preg_quote($item->getName(), '/') . '\.v\d+\.d' . $item->getDeletedTime() . '$/';
		foreach ($versions->getDirectoryListing() as $version) {
			if (preg_match($pattern, $version->getName()) === 1) {
				$version->delete();
			}
		}
		$trash->removeItem($item);
	}

	/**
	 * Say once per run what a test had to work around. On GitHub Actions the
	 * line is a workflow command, so the job shows it as a warning.
	 */
	protected static function warnOnce(string $message): void {
		static $said = [];
		if (!isset($said[$message])) {
			$said[$message] = true;
			fwrite(STDOUT, "\n::warning title=Nextcloud bug::" . $message . "\n");
		}
	}

	/**
	 * The file-cache columns that clients and Nextcloud rely on.
	 *
	 * @return array<string, mixed>
	 */
	protected function cacheEntry(File $file): array {
		$entry = $file->getStorage()->getCache()->get($file->getInternalPath());
		self::assertNotFalse($entry);
		return [
			'fileid' => $entry->getId(),
			'size' => $entry->getSize(),
			'mtime' => $entry->getMTime(),
			'storage_mtime' => $entry->getStorageMTime(),
			'etag' => $entry->getEtag(),
			'permissions' => $entry->getPermissions(),
		];
	}

	protected static function randomContent(int $size): string {
		return random_bytes($size);
	}

	/**
	 * occ files:scan of one user's files, in this process. Nextcloud's
	 * scanner takes the user id up to Nextcloud 31 and the user object later.
	 */
	protected function scanFiles(string $uid): void {
		// Its constructor changes between releases: build its arguments by type.
		$arguments = [];
		foreach ((new \ReflectionMethod(\OC\Files\Utils\Scanner::class, '__construct'))->getParameters() as $parameter) {
			$type = $parameter->getType();
			$name = $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : '';
			// Nextcloud 31 declares $user and $db without a type.
			$arguments[] = match (true) {
				$name === \OCP\IUser::class => Server::get(IUserManager::class)->get($uid),
				$name === '' && $parameter->getName() === 'user' => $uid,
				$name === '' && $parameter->getName() === 'db' => Server::get(IDBConnection::class),
				default => Server::get($name),
			};
		}
		(new \OC\Files\Utils\Scanner(...$arguments))->scan('/' . $uid . '/files');
	}

	/**
	 * Nextcloud 32 and later keep the app config of web requests in the web
	 * server's local cache for a few seconds (AppConfig::LOCAL_CACHE_TTL),
	 * which a process like this one cannot clear. Before a request to the web
	 * server, wait that long if nctier's settings changed since the last wait;
	 * the web server would still use the old ones.
	 */
	protected function webServerSeesTheSettings(): void {
		self::$appConfigTtl ??= (int)((new \ReflectionClass(\OC\AppConfig::class))->getConstant('LOCAL_CACHE_TTL') ?: 0);
		if (self::$appConfigTtl === 0) {
			return;
		}
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('configkey', 'configvalue')->from('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
			->orderBy('configkey');
		$result = $qb->executeQuery();
		$settings = [];
		while ($row = $result->fetch()) {
			// Written by nctier itself, also in the web server; web requests
			// show the state of the NAS from them, nothing else.
			if (!in_array($row['configkey'], ['health', 'last_gc', 'last_tier_run', 'offline_since', 'users_told_offline'], true)) {
				$settings[$row['configkey']] = $row['configvalue'];
			}
		}
		$result->closeCursor();
		$fingerprint = md5(serialize($settings));
		if ($fingerprint !== self::$settingsSeenByTheWebServer) {
			sleep(self::$appConfigTtl + 1);
			self::$settingsSeenByTheWebServer = $fingerprint;
		}
	}

	/**
	 * A real JPEG, so that Nextcloud can make previews of it. Noise keeps it
	 * from compressing: about 1 MB at the default size.
	 */
	protected static function photo(int $width = 1000, int $height = 1000): string {
		$image = imagecreatetruecolor($width, $height);
		for ($i = 0; $i < intdiv($width * $height, 33); $i++) {
			$colour = imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255));
			$x = random_int(0, $width - 10);
			$y = random_int(0, $height - 10);
			imagefilledrectangle($image, $x, $y, $x + random_int(1, 9), $y + random_int(1, 9), $colour);
		}
		ob_start();
		imagejpeg($image, null, 100);
		$jpeg = (string)ob_get_clean();
		self::assertGreaterThan(65536, strlen($jpeg));
		return $jpeg;
	}

	/**
	 * Invert one byte of a file in place: bit rot of the same size. Doing it
	 * twice restores the original.
	 */
	protected static function flipByte(string $path, int $offset): void {
		$handle = fopen($path, 'r+b');
		fseek($handle, $offset);
		$byte = fread($handle, 1);
		fseek($handle, $offset);
		fwrite($handle, chr(ord($byte) ^ 0xff));
		fclose($handle);
	}

	protected static function removeTree(string $dir): void {
		if (!is_dir($dir)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $entry) {
			/** @var \SplFileInfo $entry */
			$entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
		}
		rmdir($dir);
	}
}

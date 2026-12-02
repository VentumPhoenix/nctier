<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Controller;

use OCA\NcTier\AppInfo\Application;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\PinRepository;
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Db\RunRepository;
use OCA\NcTier\Service\FileTypes;
use OCA\NcTier\Service\HealthService;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\SelfTest;
use OCA\NcTier\Service\Settings;
use OCA\NcTier\Service\StorageUsage;
use OCA\NcTier\Service\StoreIdentity;
use OCA\NcTier\Service\StoreProvider;
use OCA\NcTier\Service\SweepService;
use OCA\NcTier\Service\TieringRunner;
use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\Sftp\SftpStore;
use OCA\NcTier\Store\StoreConfig;
use OCA\NcTier\Store\StoreFactory;
use OCA\NcTier\Store\UploadSource;
use OCA\NcTier\Stream\ObjectReadStream;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\ITempManager;

/**
 * JSON endpoints of the admin page. Admin-only and CSRF-protected (the
 * Nextcloud defaults for controllers).
 */
class AdminController extends Controller {
	private const NUMBER = '/^\d{1,9}$/';
	private const DAYS = '/^\d{1,5}$/';
	private const TEXT = '/^.{0,4000}$/s';
	private const YES_NO = '/^(yes|no)$/';
	private const TIME = '/^(([01]\d|2[0-3]):[0-5]\d)?$/';

	/** Settings the admin page may change, with their validation. */
	private const SETTINGS = [
		'mode' => '/^(off|dry-run|active)$/',
		'mimetypes' => '/^[a-z0-9.+*\/,\s_-]{0,4000}$/i',
		'min_size_kib' => self::NUMBER,
		'min_age_days' => self::DAYS,
		'exclude_paths' => self::TEXT,
		'exclude_users' => self::TEXT,
		'include_groups' => self::TEXT,
		'exclude_groups' => self::TEXT,
		'previews_before_tiering' => self::YES_NO,
		'window_start' => self::TIME,
		'window_end' => self::TIME,
		'upload_kibps' => self::NUMBER,
		'download_kibps' => self::NUMBER,
		'max_mib_per_run' => self::NUMBER,
		'settle_seconds' => self::NUMBER,
		'recall_on_access' => self::YES_NO,
		'cache_budget_mib' => self::NUMBER,
		'cache_ttl_days' => self::DAYS,
		'min_free_mib' => self::NUMBER,
		'gc_retention_days' => self::DAYS,
		'remote_trash_days' => self::DAYS,
		'never_delete' => self::YES_NO,
		'read_only_store' => self::YES_NO,
		'use_fs_atime' => self::YES_NO,
		'allow_user_pins' => self::YES_NO,
	];

	/** Store options per type; secrets are kept when the form sends them empty. */
	private const STORE_FIELDS = [
		'local' => ['path'],
		'sftp' => ['host', 'port', 'user', 'password', 'privateKey', 'hostKey', 'root', 'verify'],
		's3' => ['endpoint', 'region', 'bucket', 'prefix', 'accessKey', 'secretKey', 'pathStyle', 'verifyTls'],
	];
	private const SECRETS = ['password', 'privateKey', 'secretKey'];

	public function __construct(
		IRequest $request,
		private readonly Settings $settings,
		private readonly StoreProvider $stores,
		private readonly StoreFactory $storeFactory,
		private readonly StoreIdentity $identity,
		private readonly HealthService $health,
		private readonly SelfTest $selfTest,
		private readonly FileIndex $index,
		private readonly ObjectRepository $objects,
		private readonly RecallQueue $queue,
		private readonly PinRepository $pins,
		private readonly RunRepository $runs,
		private readonly TieringRunner $runner,
		private readonly ITempManager $tempManager,
		private readonly IEventDispatcher $events,
		private readonly IUserSession $userSession,
		private readonly StorageUsage $usage,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	public function status(): JSONResponse {
		$settings = [];
		foreach (array_keys(self::SETTINGS) as $key) {
			$settings[$key] = $this->settings->get($key, '');
		}
		$store = null;
		if ($this->stores->isConfigured()) {
			$config = $this->stores->config();
			$store = ['type' => $config->type, 'options' => $config->redacted()];
		}
		$lastSweep = $this->runs->last(SweepService::KIND);
		$selfTest = $this->selfTest->run();
		return new JSONResponse([
			'settings' => $settings,
			'effective' => [
				'mode' => $this->settings->mode(),
				'mimetypes' => $this->settings->mimeTypes(),
				'minSizeBytes' => $this->settings->minSizeBytes(),
				'minAgeDays' => $this->settings->minAgeDays(),
				'windowStart' => $this->settings->windowStart(),
				'windowEnd' => $this->settings->windowEnd(),
				'gcRetentionDays' => $this->settings->gcRetentionDays(),
				'remoteTrashDays' => $this->settings->remoteTrashDays(),
				// The switches of the page as they are in effect, defaults
				// included: the page knows no defaults of its own.
				'switches' => [
					'previews_before_tiering' => $this->settings->previewsBeforeTiering(),
					'recall_on_access' => $this->settings->recallOnAccess(),
					'never_delete' => $this->settings->neverDelete(),
					'read_only_store' => $this->settings->readOnlyStore(),
					'allow_user_pins' => $this->settings->allowUserPins(),
					'use_fs_atime' => $this->settings->useFilesystemAtime(),
				],
			],
			'store' => $store,
			'storeId' => $this->settings->storeId(),
			// No network access here: the page must load quickly even when the
			// NAS is offline. The health job checks the store every 5 minutes.
			'problems' => $this->health->problems(false, $selfTest),
			'health' => json_decode($this->settings->get('health', 'null'), true),
			'selfTest' => $selfTest,
			'files' => $this->index->statistics(),
			'objects' => $this->objects->statistics($this->settings->storeId()),
			// Where the data is: on this server, on the NAS, or on both.
			'usage' => $this->usage->summary(),
			'recallQueue' => $this->queue->count(),
			'fileTypes' => FileTypes::CATEGORIES,
			'pins' => $this->pins->count(),
			'lastSweep' => $lastSweep === null ? null : ['status' => $lastSweep->status, 'startedAt' => $lastSweep->startedAt, 'stats' => $lastSweep->stats],
			'lastTierRun' => json_decode($this->settings->get('last_tier_run', 'null'), true),
		]);
	}

	/**
	 * @param array<string, string> $settings
	 */
	public function saveSettings(array $settings): JSONResponse {
		$errors = [];
		foreach ($settings as $key => $value) {
			$settings[$key] = $value = self::normalized((string)$key, (string)$value);
			$pattern = self::SETTINGS[$key] ?? null;
			if ($pattern === null) {
				$errors[] = 'Unknown setting ' . $key;
				continue;
			}
			if (preg_match($pattern, (string)$value) !== 1) {
				$errors[] = 'Invalid value for ' . $key;
			}
		}
		if (($settings['mode'] ?? '') === Settings::MODE_ACTIVE && $this->selfTest->hasErrors()) {
			$errors[] = 'Tiering cannot be activated while the environment check reports errors';
		}
		if ($errors !== []) {
			return new JSONResponse(['errors' => $errors], Http::STATUS_BAD_REQUEST);
		}
		$changes = [];
		foreach ($settings as $key => $value) {
			$before = $this->settings->get($key, '');
			if ($before !== $value) {
				$changes[] = $key . ' ' . self::shown($before) . ' -> ' . self::shown($value);
			}
			$this->settings->set($key, $value);
		}
		if ($changes !== []) {
			$this->audit('Cold storage settings changed by "%s": %s', ['changes' => implode('; ', $changes)]);
		}
		return new JSONResponse(['saved' => true]);
	}

	/**
	 * File types may come as a JSON array, the other way they can be stored
	 * (occ): they are saved as the list the page shows. Other lists stay as
	 * they are, as a path may contain a comma.
	 */
	private static function normalized(string $key, string $value): string {
		$value = trim($value);
		if ($key !== 'mimetypes' || !str_starts_with($value, '[')) {
			return $value;
		}
		$decoded = json_decode($value, true);
		if (!is_array($decoded) || !array_is_list($decoded)) {
			return $value;
		}
		$patterns = [];
		foreach ($decoded as $pattern) {
			if (!is_string($pattern)) {
				// Refused by the validation, as it starts with "[".
				return $value;
			}
			if (trim($pattern) !== '') {
				$patterns[] = trim($pattern);
			}
		}
		return implode(', ', $patterns);
	}

	/**
	 * @param array<string, string> $options
	 */
	public function saveStore(string $type, array $options): JSONResponse {
		try {
			$config = $this->mergedConfig($type, $options);
			$this->storeFactory->create($config);
		} catch (\Throwable $e) {
			return new JSONResponse(['errors' => [$e->getMessage()]], Http::STATUS_BAD_REQUEST);
		}
		$before = $this->stores->isConfigured() ? $this->stores->config() : null;
		$this->stores->saveConfig($config);
		$this->audit('Cold storage connection changed by "%s": %s', ['changes' => self::connectionChanges($before, $config)]);
		return new JSONResponse(['saved' => true, 'store' => ['type' => $config->type, 'options' => $config->redacted()]]);
	}

	/**
	 * What changed in the connection, for the audit log: secrets only by
	 * name, never their values.
	 */
	private static function connectionChanges(?StoreConfig $before, StoreConfig $after): string {
		$changes = [];
		$old = [];
		if ($before === null || $before->type !== $after->type) {
			$changes[] = 'type ' . $after->type;
		} else {
			$old = $before->options;
		}
		foreach ($after->options as $key => $value) {
			$previous = $old[$key] ?? null;
			if ($previous === $value) {
				continue;
			}
			$changes[] = in_array($key, self::SECRETS, true) ? $key . ' changed' : $key . ' ' . self::shown($previous) . ' -> ' . self::shown($value);
		}
		foreach (array_keys(array_diff_key($old, $after->options)) as $key) {
			$changes[] = $key . ' removed';
		}
		return $changes === [] ? 'nothing' : implode(', ', $changes);
	}

	private static function shown(mixed $value): string {
		return match (true) {
			$value === null, $value === '' => '(none)',
			is_bool($value) => $value ? 'yes' : 'no',
			is_scalar($value) => (string)$value,
			default => json_encode($value) ?: '?',
		};
	}

	/**
	 * Nextcloud's audit log (app admin_audit) records what an administrator
	 * changes here: where users' files go, with which credentials, and when.
	 *
	 * @param array<string, string> $parameters for the further %s of $message
	 */
	private function audit(string $message, array $parameters = []): void {
		$user = (string)$this->userSession->getUser()?->getUID();
		$this->events->dispatchTyped(new CriticalActionPerformedEvent($message, ['user' => $user] + $parameters));
	}

	/**
	 * Full round trip against the saved configuration: connect, verify the
	 * marker if initialised, upload, verify, read back and delete a test object.
	 */
	public function testStore(): JSONResponse {
		$steps = [];
		try {
			$store = $this->stores->store();
			$store->ping();
			$steps[] = 'Connected to ' . $store->describe();
			$steps[] = 'Verification: ' . $store->capabilities()->verificationMethod;
			if ($this->settings->storeId() !== null) {
				$this->identity->assertMatches($store);
				$steps[] = 'Store marker matches';
			} else {
				$steps[] = 'Not initialised yet';
			}
			if ($this->settings->readOnlyStore()) {
				$steps[] = 'The store is configured read-only: no test object was written';
				$this->stores->markUp();
				return new JSONResponse(['ok' => true, 'steps' => $steps]);
			}
			$temp = $this->tempManager->getTemporaryFile();
			$data = random_bytes(256 * 1024);
			file_put_contents($temp, $data);
			// No layout here: the upload makes the directories it needs, and a
			// location tested before it is initialised must stay acceptable.
			$key = ObjectPaths::newKey();
			$started = microtime(true);
			$result = $store->upload($key, new UploadSource($temp, strlen($data), ['purpose' => 'connection test']));
			try {
				$stream = ObjectReadStream::open($store->rangeReader($key), $result->size, $result->sha256);
				$read = stream_get_contents($stream);
				fclose($stream);
				if ($read !== $data) {
					throw new \RuntimeException('The test object did not read back identically');
				}
			} finally {
				$store->deleteUnreferenced($key);
			}
			$steps[] = sprintf('Upload, verification and read-back of 256 KiB took %.2f s', microtime(true) - $started);
			$this->stores->markUp();
			return new JSONResponse(['ok' => true, 'steps' => $steps]);
		} catch (\Throwable $e) {
			return new JSONResponse(['ok' => false, 'steps' => $steps, 'error' => $e->getMessage()]);
		}
	}

	public function hostKey(string $host, int $port = 22): JSONResponse {
		try {
			return new JSONResponse(['fingerprint' => SftpStore::probeHostKey($host, $port, 10)]);
		} catch (\Throwable $e) {
			return new JSONResponse(['errors' => [$e->getMessage()]], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Generate an SSH key pair, keep the private key in the store
	 * configuration and return the public key for the NAS.
	 */
	public function keyPair(): JSONResponse {
		if (!$this->stores->isConfigured() || $this->stores->config()->type !== 'sftp') {
			return new JSONResponse(['errors' => ['Save an SFTP configuration first']], Http::STATUS_BAD_REQUEST);
		}
		$pair = SftpStore::generateKeyPair('nctier@' . (gethostname() ?: 'nextcloud'));
		$this->stores->saveConfig($this->stores->config()->with(['privateKey' => $pair['private'], 'password' => '']));
		$this->audit('New key pair for logging in to the cold storage generated by "%s"');
		return new JSONResponse(['publicKey' => $pair['public']]);
	}

	public function initStore(): JSONResponse {
		try {
			$storeId = $this->identity->initialize($this->stores->store());
			$this->audit('Cold storage initialised by "%s": store %s', ['store' => $storeId]);
			return new JSONResponse(['storeId' => $storeId]);
		} catch (\Throwable $e) {
			return new JSONResponse(['errors' => [$e->getMessage()]], Http::STATUS_BAD_REQUEST);
		}
	}

	public function dryRun(): JSONResponse {
		try {
			$report = $this->runner->runUploads(new RunOptions(true, true, null, 5000));
			return new JSONResponse([
				'notRun' => $report->notRun,
				'candidates' => $report->candidates,
				'candidateBytes' => $report->candidateBytes,
				'sample' => $report->sample,
				'limited' => $report->candidates >= 5000,
			]);
		} catch (\Throwable $e) {
			return new JSONResponse(['errors' => [$e->getMessage()]], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param array<string, string> $options
	 */
	private function mergedConfig(string $type, array $options): StoreConfig {
		$fields = self::STORE_FIELDS[$type] ?? null;
		if ($fields === null) {
			throw new \InvalidArgumentException('Unknown store type');
		}
		$current = $this->stores->isConfigured() ? $this->stores->config() : null;
		// A password typed in means logging in with it. The private key, which
		// would be used first, is not kept then, just as generating a key pair
		// drops the password.
		$newPassword = !in_array(trim((string)($options['password'] ?? '')), ['', '***'], true);
		$merged = [];
		foreach ($fields as $field) {
			$value = trim((string)($options[$field] ?? ''));
			$isSecret = in_array($field, self::SECRETS, true);
			$keep = $isSecret && !($field === 'privateKey' && $newPassword);
			if ($keep && ($value === '' || $value === '***') && $current !== null && $current->type === $type) {
				$value = $current->string($field);
			}
			if ($value !== '') {
				$merged[$field] = $value;
			}
		}
		// Options the page has no field for, such as a timeout set with occ,
		// stay as they are.
		if ($current !== null && $current->type === $type) {
			foreach ($current->options as $field => $value) {
				if (!in_array($field, $fields, true)) {
					$merged[$field] = $value;
				}
			}
		}
		return new StoreConfig($type, $merged);
	}
}

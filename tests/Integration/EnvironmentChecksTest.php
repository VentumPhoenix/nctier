<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Controller\AdminController;
use OCA\NcTier\Service\HealthService;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\SelfTest;
use OCA\NcTier\Service\Settings;
use OCA\NcTier\Service\TieringRunner;
use OC\Core\Command\Encryption\Disable as DisableEncryption;
use OC\Core\Command\Encryption\Enable as EnableEncryption;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\Server;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Environments nctier must refuse to tier in (design §1 non-goals, §14),
 * and the warnings it gives about weaker ones.
 *
 * Most cases cannot be set up for real in a running instance (object
 * storage as primary storage, a file system without sparse files), so the
 * checks run against a mocked configuration. One test switches the real
 * encryption flag to show that tiering really stops.
 */
final class EnvironmentChecksTest extends IntegrationTestCase {
	private string $dataDir;

	protected function setUp(): void {
		parent::setUp();
		$this->dataDir = sys_get_temp_dir() . '/nctier-selftest-' . bin2hex(random_bytes(4));
		mkdir($this->dataDir);
	}

	protected function tearDown(): void {
		self::removeTree($this->dataDir);
		parent::tearDown();
	}

	public function testHealthyEnvironmentHasNoErrorsOrWarnings(): void {
		$checks = $this->checks();
		foreach ($checks as $name => $check) {
			self::assertSame('ok', $check['status'], $name . ': ' . $check['message']);
		}
		self::assertEqualsCanonicalizing(['storage', 'encryption', 'sparse-files', 'background-jobs', 'file-locking', 'memory-cache'], array_keys($checks));
	}

	public function testObjectStorageAsPrimaryStorageIsRefused(): void {
		self::assertSame('error', $this->checks(system: ['objectstore' => ['class' => 'OC\Files\ObjectStore\S3']])['storage']['status']);
		self::assertSame('error', $this->checks(system: ['objectstore_multibucket' => ['class' => 'OC\Files\ObjectStore\S3']])['storage']['status']);
	}

	public function testServerSideEncryptionIsRefused(): void {
		self::assertSame('error', $this->checks(app: ['core.encryption_enabled' => 'yes'])['encryption']['status']);
	}

	public function testFileSystemWithoutSparseFilesIsRefused(): void {
		$check = $this->checks(allocated: 64 * 1024 * 1024)['sparse-files'];
		self::assertSame('error', $check['status']);
		self::assertStringContainsString('does not support sparse files', $check['message']);
		self::assertSame([], glob($this->dataDir . '/.nctier-sparse-probe-*'), 'The probe file must be removed');
	}

	public function testUnwritableDataDirectoryIsRefused(): void {
		self::assertSame('error', $this->checks(system: ['datadirectory' => $this->dataDir . '/does-not-exist'])['sparse-files']['status']);
	}

	public function testWeakerSetupsOnlyWarn(): void {
		$checks = $this->checks(system: ['filelocking.enabled' => false], app: ['core.backgroundjobs_mode' => 'ajax'], distributedCache: false);
		self::assertSame('warning', $checks['background-jobs']['status']);
		self::assertSame('warning', $checks['file-locking']['status']);
		self::assertSame('warning', $checks['memory-cache']['status']);
		self::assertNotContains('error', array_column($checks, 'status'));
	}

	/**
	 * With the real configuration: an error stops tiering, also with
	 * --force, and shows up as a problem; once it is gone, tiering resumes.
	 */
	public function testTieringStopsWhileServerSideEncryptionIsEnabled(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		$this->withServerSideEncryption(function (): void {
			$runner = Server::get(TieringRunner::class);
			self::assertStringContainsString('encryption', (string)$runner->runUploads(new RunOptions(false, true))->notRun);
			self::assertStringContainsString('encryption', (string)$runner->runEvictions(new RunOptions(false, true))->notRun);
			self::assertArrayHasKey('selftest-encryption', Server::get(HealthService::class)->problems(false));
		});
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));

		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	/**
	 * The admin page refuses to switch to Active while the environment check
	 * reports an error, and accepts the same switch once the error is gone.
	 */
	public function testTheAdminPageRefusesToActivateWhileTheEnvironmentCheckReportsErrors(): void {
		$controller = Server::get(AdminController::class);
		$this->settings->set('mode', Settings::MODE_DRY_RUN);
		$this->withServerSideEncryption(function () use ($controller): void {
			$response = $controller->saveSettings(['mode' => Settings::MODE_ACTIVE]);
			self::assertSame(400, $response->getStatus());
			self::assertSame(['Tiering cannot be activated while the environment check reports errors'], $response->getData()['errors']);
			self::assertSame(Settings::MODE_DRY_RUN, $this->settings->mode(), 'A refused activation changes nothing');
		});

		self::assertSame(200, $controller->saveSettings(['mode' => Settings::MODE_ACTIVE])->getStatus());
		self::assertSame(Settings::MODE_ACTIVE, $this->settings->mode());
	}

	/**
	 * Runs $check with Nextcloud's real server-side encryption switched on,
	 * and switches it off again afterwards, also when $check fails.
	 */
	private function withServerSideEncryption(\Closure $check): void {
		// Nextcloud's own commands store the setting with the type the release
		// reads it with (a string up to Nextcloud 31, a boolean later). The
		// enable command fails without an encryption module, after setting it.
		// A value stored with another type would make it fail before that.
		Server::get(IAppConfig::class)->deleteKey('core', 'encryption_enabled');
		(new CommandTester(Server::get(EnableEncryption::class)))->execute([]);
		self::assertTrue(Server::get(IEncryptionManager::class)->isEnabled());
		try {
			$check();
		} finally {
			(new CommandTester(Server::get(DisableEncryption::class)))->execute([]);
		}
		self::assertFalse(Server::get(IEncryptionManager::class)->isEnabled());
	}

	/**
	 * @param array<string, mixed> $system config.php values
	 * @param array<string, string> $app app config values as "app.key"
	 * @return array<string, array{check: string, status: string, message: string}>
	 */
	private function checks(array $system = [], array $app = [], bool $distributedCache = true, ?int $allocated = null): array {
		$system += ['datadirectory' => $this->dataDir];
		$app += ['core.backgroundjobs_mode' => 'cron'];
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(static fn (string $key, mixed $default = '') => $system[$key] ?? $default);
		$config->method('getSystemValueString')->willReturnCallback(static fn (string $key, string $default = '') => (string)($system[$key] ?? $default));
		$config->method('getSystemValueBool')->willReturnCallback(static fn (string $key, bool $default = false) => (bool)($system[$key] ?? $default));
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(static fn (string $appId, string $key, string $default = '') => $app[$appId . '.' . $key] ?? $default);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn($distributedCache);
		$encryption = $this->createMock(IEncryptionManager::class);
		$encryption->method('isEnabled')->willReturn(($app['core.encryption_enabled'] ?? 'no') === 'yes');

		$selfTest = $allocated === null
			? new SelfTest($config, $appConfig, $cacheFactory, $encryption)
			: new class($config, $appConfig, $cacheFactory, $encryption, $allocated) extends SelfTest {
				public function __construct(IConfig $config, IAppConfig $appConfig, ICacheFactory $cacheFactory, IEncryptionManager $encryption, private readonly int $allocated) {
					parent::__construct($config, $appConfig, $cacheFactory, $encryption);
				}

				protected function allocatedBytes(string $path): ?int {
					return $this->allocated;
				}
			};
		$checks = [];
		foreach ($selfTest->run() as $check) {
			$checks[$check['check']] = $check;
		}
		return $checks;
	}
}

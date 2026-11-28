<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\BackgroundJob\HealthJob;
use OCA\NcTier\BackgroundJob\MaintenanceJob;
use OCA\NcTier\BackgroundJob\RecallJob;
use OCA\NcTier\BackgroundJob\TierJob;
use OCA\NcTier\Controller\AdminController;
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Service\ManifestService;
use OCA\NcTier\Service\StoreIdentity;
use OCA\NcTier\Store\StoreConfig;
use OCA\NcTier\Store\StoreException;
use OCP\BackgroundJob\IJob;
use OCP\Server;

/**
 * Configuration safety, the admin endpoints, background jobs and the
 * disaster-recovery manifest.
 */
final class AdministrationTest extends IntegrationTestCase {
	public function testNewEmptyStoreIsRefusedWhileColdFilesExist(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$oldStoreId = $this->settings->storeId();

		// The admin points the configuration at a new, empty location by mistake.
		$newDir = '/srv/nas/new-' . bin2hex(random_bytes(4));
		mkdir($newDir, 0770, true);
		$this->stores->saveConfig(new StoreConfig('local', ['path' => $newDir]));
		try {
			Server::get(StoreIdentity::class)->initialize($this->stores->store());
			self::fail('Initialising a new store must be refused while cold files exist');
		} catch (StoreException $e) {
			self::assertStringContainsString('objects belong to the configured store', $e->getMessage());
		} finally {
			self::removeTree($newDir);
		}
		self::assertSame($oldStoreId, $this->settings->storeId());
	}

	public function testStoreMarkerOfAnotherInstanceIsRefused(): void {
		$dir = '/srv/nas/foreign-' . bin2hex(random_bytes(4));
		mkdir($dir, 0770, true);
		file_put_contents($dir . '/nctier.json', json_encode(['format' => 'nctier-store', 'version' => 1, 'storeId' => '11111111-2222-4333-8444-555555555555', 'instanceId' => 'someone-else']));
		$this->stores->saveConfig(new StoreConfig('local', ['path' => $dir]));
		$this->settings->setStoreId(null);
		try {
			Server::get(StoreIdentity::class)->initialize($this->stores->store());
			self::fail('A store of another instance must not be taken over');
		} catch (StoreException $e) {
			self::assertStringContainsString('another Nextcloud instance', $e->getMessage());
		} finally {
			self::removeTree($dir);
		}
	}

	public function testNonEmptyDirectoryIsNotAdopted(): void {
		$dir = '/srv/nas/photos-' . bin2hex(random_bytes(4));
		mkdir($dir, 0770, true);
		file_put_contents($dir . '/IMG_0001.jpg', 'somebody else\'s photo');
		$this->stores->saveConfig(new StoreConfig('local', ['path' => $dir]));
		$this->settings->setStoreId(null);
		try {
			Server::get(StoreIdentity::class)->initialize($this->stores->store());
			self::fail('A non-empty directory must not be initialised');
		} catch (StoreException $e) {
			self::assertStringContainsString('not empty', $e->getMessage());
		} finally {
			self::removeTree($dir);
		}
	}

	public function testAdminEndpoints(): void {
		$controller = Server::get(AdminController::class);
		$status = $controller->status()->getData();
		foreach (['settings', 'effective', 'store', 'storeId', 'problems', 'selfTest', 'files', 'objects'] as $key) {
			self::assertArrayHasKey($key, $status);
		}
		$checks = array_column($status['selfTest'], 'status', 'check');
		self::assertSame('ok', $checks['sparse-files']);

		self::assertSame(400, $controller->saveSettings(['min_age_days' => 'abc'])->getStatus());
		self::assertSame(400, $controller->saveSettings(['no_such_setting' => '1'])->getStatus());
		self::assertSame(200, $controller->saveSettings(['min_age_days' => '45', 'window_start' => '02:00'])->getStatus());
		self::assertSame(45, $this->settings->minAgeDays());
		$this->settings->set('min_age_days', '1');

		// Secrets are kept when the form sends them empty, and never returned.
		$this->stores->saveConfig(new StoreConfig('sftp', ['host' => 'nas', 'user' => 'u', 'password' => 'secret-1', 'hostKey' => 'SHA256:x']));
		$response = $controller->saveStore('sftp', ['host' => 'nas2', 'user' => 'u', 'password' => '', 'hostKey' => 'SHA256:x']);
		self::assertSame(200, $response->getStatus());
		self::assertSame('secret-1', $this->stores->config()->string('password'));
		self::assertSame('nas2', $this->stores->config()->string('host'));
		self::assertSame('***', $controller->status()->getData()['store']['options']['password']);
	}

	public function testBackgroundJobsRun(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);

		$this->runJob(TierJob::class);
		$this->runJob(TierJob::class);
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));

		Server::get(RecallQueue::class)->request($file->getId(), time());
		$this->runJob(RecallJob::class);
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame(0, Server::get(RecallQueue::class)->count());

		$this->runJob(HealthJob::class);
		$health = json_decode($this->settings->get('health', 'null'), true);
		self::assertIsArray($health);
		self::assertArrayNotHasKey('store-offline', $health['problems']);

		$this->runJob(MaintenanceJob::class);
		self::assertFileExists($this->storeDir . '/manifests/latest.txt');
	}

	public function testManifestListsColdFiles(): void {
		$uid = $this->createUser();
		$content = self::randomContent(200_000);
		$file = $this->writeFile($uid, 'Photos/2019/beach.jpg', $content);
		$this->age($file);
		$this->tier();

		self::assertGreaterThanOrEqual(1, Server::get(ManifestService::class)->write());
		$name = trim((string)file_get_contents($this->storeDir . '/manifests/latest.txt'));
		$lines = array_filter(explode("\n", (string)gzdecode((string)file_get_contents($this->storeDir . '/manifests/' . $name))));
		$entries = array_map(static fn (string $line): array => json_decode($line, true), $lines);
		$mine = array_values(array_filter($entries, static fn (array $e): bool => $e['owner'] === $uid));
		self::assertCount(1, $mine);
		self::assertSame('files/Photos/2019/beach.jpg', $mine[0]['path']);
		self::assertSame(hash('sha256', $content), $mine[0]['sha256']);
		self::assertFileExists($this->storeDir . '/objects/' . substr($mine[0]['key'], 0, 2) . '/' . substr($mine[0]['key'], 2, 2) . '/' . $mine[0]['key']);
	}

	/**
	 * @param class-string<IJob> $class
	 */
	private function runJob(string $class): void {
		$job = Server::get($class);
		$method = new \ReflectionMethod($job, 'run');
		$method->setAccessible(true);
		$method->invoke($job, null);
	}
}

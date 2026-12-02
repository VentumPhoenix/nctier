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
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\StorageUsage;
use OCA\NcTier\Service\StoreIdentity;
use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\Sftp\SftpStore;
use OCA\NcTier\Store\StoreConfig;
use OCA\NcTier\Store\StoreException;
use OCA\NcTier\Store\UploadSource;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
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

	/**
	 * The way the admin page sets a store up: save, test the connection,
	 * initialise. The test leaves nctier's directories behind (the SFTP
	 * hash probe too); they do not count as someone else's data.
	 */
	public function testANewSftpLocationCanBeInitialisedAfterAConnectionTest(): void {
		$controller = Server::get(AdminController::class);
		$fingerprint = (string)$controller->hostKey('sftp-shell', 2222)->getData()['fingerprint'];
		$controller->saveStore('sftp', ['host' => 'sftp-shell', 'port' => '2222', 'user' => 'nas', 'password' => 'nas-password',
			'hostKey' => $fingerprint, 'root' => 'fresh-' . bin2hex(random_bytes(4))]);
		$this->settings->setStoreId(null);

		$test = $controller->testStore()->getData();
		self::assertTrue($test['ok'], (string)($test['error'] ?? ''));
		self::assertContains('Not initialised yet', $test['steps']);
		self::assertNotSame([], $this->stores->store()->listRoot(), 'The test left directories behind');

		$init = $controller->initStore();
		self::assertSame(200, $init->getStatus(), json_encode($init->getData()));
		self::assertSame($init->getData()['storeId'], $this->settings->storeId());
		$test = $controller->testStore()->getData();
		self::assertTrue($test['ok'], (string)($test['error'] ?? ''));
		self::assertContains('Store marker matches', $test['steps']);
	}

	/**
	 * Objects without a marker belong to a store whose marker was lost: not
	 * a new location.
	 */
	public function testObjectsWithoutAMarkerAreNotTakenForANewStore(): void {
		$dir = '/srv/nas/lost-marker-' . bin2hex(random_bytes(4));
		mkdir($dir, 0770, true);
		$this->stores->saveConfig(new StoreConfig('local', ['path' => $dir]));
		$store = $this->stores->store();
		$temp = (string)tempnam(sys_get_temp_dir(), 'nctier-');
		file_put_contents($temp, self::randomContent(1000));
		$store->upload(ObjectPaths::newKey(), new UploadSource($temp, 1000));
		unlink($temp);
		$this->settings->setStoreId(null);
		try {
			Server::get(StoreIdentity::class)->initialize($store);
			self::fail('Objects without a marker must not be taken for a new store');
		} catch (StoreException $e) {
			self::assertStringContainsString('no store marker', $e->getMessage());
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

	/**
	 * The admin page shows every switch as it is in effect, a default
	 * included; it has no defaults of its own that could differ from these.
	 */
	public function testTheAdminPageShowsEverySwitchAsItIsInEffect(): void {
		$this->settings->set('use_fs_atime', '');
		$this->settings->set('previews_before_tiering', 'no');

		$switches = Server::get(AdminController::class)->status()->getData()['effective']['switches'];

		self::assertTrue($switches['use_fs_atime'], 'Never set: on, as the server has it');
		self::assertFalse($switches['previews_before_tiering']);
		preg_match_all('/<input type="checkbox" name="([a-z_]+)"/', (string)file_get_contents(__DIR__ . '/../../templates/admin.php'), $match);
		self::assertEqualsCanonicalizing($match[1], array_keys($switches), 'Every switch of the page');
	}

	public function testAdminEndpoints(): void {
		$controller = Server::get(AdminController::class);
		$status = $controller->status()->getData();
		foreach (['settings', 'effective', 'store', 'storeId', 'problems', 'selfTest', 'files', 'objects', 'usage'] as $key) {
			self::assertArrayHasKey($key, $status);
		}
		$checks = array_column($status['selfTest'], 'status', 'check');
		self::assertSame('ok', $checks['sparse-files']);

		self::assertSame(400, $controller->saveSettings(['min_age_days' => 'abc'])->getStatus());
		self::assertSame(400, $controller->saveSettings(['no_such_setting' => '1'])->getStatus());
		self::assertSame(200, $controller->saveSettings(['min_age_days' => '45', 'window_start' => '02:00'])->getStatus());
		self::assertSame(45, $this->settings->minAgeDays());
		$this->settings->set('min_age_days', '1');
		// File types as a JSON array, as occ can store them, are saved as the
		// list the page shows; anything else in such an array is refused.
		self::assertSame(200, $controller->saveSettings(['mimetypes' => '["image/*", " *.iso "]'])->getStatus());
		self::assertSame('image/*, *.iso', $this->settings->get('mimetypes', ''));
		self::assertSame(['image/*', '*.iso'], $this->settings->mimeTypes());
		self::assertSame(400, $controller->saveSettings(['mimetypes' => '["image/*", 3]'])->getStatus());
		self::assertSame(400, $controller->saveSettings(['mimetypes' => '{"a": "image/*"}'])->getStatus());
		self::assertSame('image/*, *.iso', $this->settings->get('mimetypes', ''));

		// Secrets are kept when the form sends them empty, and never returned.
		// Options the page has no field for (a timeout set with occ) stay.
		$this->stores->saveConfig(new StoreConfig('sftp', ['host' => 'nas', 'user' => 'u', 'password' => 'secret-1', 'hostKey' => 'SHA256:x', 'timeout' => '90']));
		$response = $controller->saveStore('sftp', ['host' => 'nas2', 'user' => 'u', 'password' => '', 'hostKey' => 'SHA256:x']);
		self::assertSame(200, $response->getStatus());
		self::assertSame('secret-1', $this->stores->config()->string('password'));
		self::assertSame('nas2', $this->stores->config()->string('host'));
		self::assertSame(90, $this->stores->config()->int('timeout', 30), 'The timeout set with occ');
		self::assertSame('***', $controller->status()->getData()['store']['options']['password']);

		// Another type of store starts afresh.
		self::assertSame(200, $controller->saveStore('local', ['path' => '/srv/nas/elsewhere'])->getStatus());
		self::assertSame(['path' => '/srv/nas/elsewhere'], $this->stores->config()->options);
	}

	/**
	 * The card "Where the data is" of the admin page: the files in the user
	 * folders only on this server, on this server and on the NAS, and only on
	 * the NAS; what nctier keeps on the NAS; and the disk of this server.
	 */
	public function testTheAdminPageShowsWhereTheDataIs(): void {
		$usage = Server::get(StorageUsage::class);
		$uid = $this->createUser();
		// The first file sets up the user's folder, with whatever comes with it.
		$this->writeFile($uid, 'first.txt', 'x');
		$before = $usage->summary();

		$this->writeFile($uid, 'Photos/hot.jpg', self::randomContent(200_000));
		$this->age($this->writeFile($uid, 'Photos/cold.jpg', self::randomContent(300_000)));
		$this->age($this->writeFile($uid, 'Photos/back.jpg', self::randomContent(400_000)));
		$this->tier();
		self::assertTrue(Server::get(RecallService::class)->recallFile($this->file($uid, 'Photos/back.jpg')->getId(), false)->isDone());
		$after = $usage->summary();

		$grew = static fn (string $part): int => $after['userFiles'][$part] - $before['userFiles'][$part];
		self::assertSame(200_000, $grew('hot'), 'Only on this server');
		self::assertSame(400_000, $grew('cached'), 'On this server and on the NAS');
		self::assertSame(300_000, $grew('cold'), 'Only on the NAS');
		self::assertSame(0, $grew('elsewhere'), 'Nothing outside the user folders');
		self::assertSame(700_000, $after['nas']['present'] - $before['nas']['present'], 'Both are kept on the NAS');
		self::assertGreaterThan(0, $after['server']['total'] ?? 0);
		self::assertLessThanOrEqual($after['server']['total'], $after['server']['free']);

		$shown = Server::get(AdminController::class)->status()->getData()['usage'];
		self::assertSame($after['userFiles'], $shown['userFiles'], 'The page gets the same');
		self::assertSame($after['nas'], $shown['nas']);
	}

	/**
	 * The admin page runs the environment check once per status request and
	 * hands its result to the health check, which then takes it as it is.
	 */
	public function testTheHealthCheckTakesTheSelfTestItIsHanded(): void {
		$problems = Server::get(\OCA\NcTier\Service\HealthService::class)->problems(false, [
			['check' => 'handed', 'status' => 'error', 'message' => 'A result handed over'],
			['check' => 'fine', 'status' => 'ok', 'message' => 'Fine'],
		]);

		self::assertSame('A result handed over', $problems['selftest-handed'] ?? null);
		self::assertArrayNotHasKey('selftest-fine', $problems);

		$status = Server::get(AdminController::class)->status()->getData();
		$errors = array_filter($status['selfTest'], static fn (array $check): bool => $check['status'] === 'error');
		foreach ($errors as $check) {
			self::assertSame($check['message'], $status['problems']['selftest-' . $check['check']] ?? null);
		}
	}

	/**
	 * What an administrator changes on the admin page goes to Nextcloud's
	 * audit log (app admin_audit): where users' files go, and how. Secrets
	 * only by name.
	 */
	public function testChangesOnTheAdminPageGoToTheAuditLog(): void {
		$logged = [];
		Server::get(IEventDispatcher::class)->addListener(CriticalActionPerformedEvent::class, static function (CriticalActionPerformedEvent $event) use (&$logged): void {
			$logged[] = vsprintf($event->getLogMessage(), array_values($event->getParameters()));
		});
		$admin = $this->createUser();
		$this->loginAsUser($admin);
		$controller = Server::get(AdminController::class);
		$fingerprint = SftpStore::probeHostKey('sftp-shell', 2222, 10);

		$controller->saveStore('sftp', ['host' => 'sftp-shell', 'port' => '2222', 'user' => 'nas', 'password' => 'secret-in-the-log?', 'hostKey' => $fingerprint, 'root' => 'audit-' . bin2hex(random_bytes(4))]);
		$controller->saveSettings(['mode' => 'dry-run', 'min_age_days' => '30']);
		$controller->saveSettings(['min_age_days' => '30']);
		$controller->keyPair();

		self::assertCount(3, $logged, implode("\n", $logged));
		self::assertStringContainsString('connection changed by "' . $admin . '": type sftp', $logged[0]);
		self::assertStringContainsString('host (none) -> sftp-shell', $logged[0]);
		self::assertStringContainsString('password changed', $logged[0]);
		self::assertStringContainsString('settings changed by "' . $admin . '"', $logged[1]);
		self::assertStringContainsString('min_age_days 1 -> 30', $logged[1]);
		self::assertStringContainsString('key pair', $logged[2]);
		self::assertStringNotContainsString('secret-in-the-log?', implode("\n", $logged), 'Never a secret');
	}

	public function testStoreEndpointsOfTheAdminPage(): void {
		$controller = Server::get(AdminController::class);

		$fingerprint = $controller->hostKey('sftp-shell', 2222)->getData()['fingerprint'] ?? null;
		self::assertSame(SftpStore::probeHostKey('sftp-shell', 2222, 10), $fingerprint);
		self::assertSame(400, $controller->hostKey('sftp-shell', 2299)->getStatus(), 'No server there');

		$test = $controller->testStore()->getData();
		self::assertTrue($test['ok'], (string)($test['error'] ?? ''));
		self::assertContains('Store marker matches', $test['steps']);

		$uid = $this->createUser();
		$this->age($this->writeFile($uid, 'a.jpg', self::randomContent(200_000)));
		self::assertGreaterThanOrEqual(1, $controller->dryRun()->getData()['candidates']);
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));

		// A new, empty location is tested, then initialised from the page.
		$fresh = '/srv/nas/fresh-' . bin2hex(random_bytes(4));
		mkdir($fresh, 0770, true);
		$this->storeDir = $fresh;
		$this->stores->saveConfig(new StoreConfig('local', ['path' => $fresh]));
		$this->settings->setStoreId(null);
		$test = $controller->testStore()->getData();
		self::assertTrue($test['ok'], (string)($test['error'] ?? ''));
		self::assertContains('Not initialised yet', $test['steps']);
		$storeId = $controller->initStore()->getData()['storeId'] ?? null;
		self::assertIsString($storeId);
		self::assertSame($storeId, $this->settings->storeId());
		self::assertFileExists($fresh . '/nctier.json');

		// Key pairs only make sense for SFTP; the private key replaces the password.
		self::assertSame(400, $controller->keyPair()->getStatus());
		$controller->saveStore('sftp', ['host' => 'sftp-shell', 'port' => '2222', 'user' => 'nas', 'password' => 'nas-password', 'hostKey' => (string)$fingerprint]);
		$public = $controller->keyPair()->getData()['publicKey'] ?? '';
		self::assertStringStartsWith('ssh-rsa ', $public);
		self::assertStringContainsString('PRIVATE KEY', $this->stores->config()->string('privateKey'));
		self::assertSame('', $this->stores->config()->string('password'));

		// Saved again without a password: the key stays. With a password typed
		// in: back to logging in with it.
		$sftp = ['host' => 'sftp-shell', 'port' => '2222', 'user' => 'nas', 'hostKey' => (string)$fingerprint];
		$controller->saveStore('sftp', $sftp + ['password' => '']);
		self::assertStringContainsString('PRIVATE KEY', $this->stores->config()->string('privateKey'));
		$controller->saveStore('sftp', $sftp + ['password' => 'nas-password']);
		self::assertSame('', $this->stores->config()->string('privateKey'));
		self::assertSame('nas-password', $this->stores->config()->string('password'));
	}

	public function testStoreCredentialsAreEncryptedInTheDatabase(): void {
		$this->stores->saveConfig(new StoreConfig('sftp', ['host' => 'nas', 'user' => 'u', 'password' => 'plain-secret-1234', 'hostKey' => 'SHA256:x']));

		$qb = Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->select('configvalue')->from('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter('nctier')))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter('store_config')));
		$raw = (string)$qb->executeQuery()->fetchOne();

		self::assertNotSame('', $raw);
		self::assertStringNotContainsString('plain-secret-1234', $raw, 'The password must not be readable in the database');
		self::assertSame('plain-secret-1234', $this->stores->config()->string('password'));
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

	/**
	 * The daily maintenance job sweeps and audits once a week and writes the
	 * manifest every day (design §10.2).
	 */
	public function testMaintenanceSweepsAndAuditsWeeklyAndWritesTheManifestDaily(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg');
		$runs = Server::get(\OCA\NcTier\Db\RunRepository::class);
		$this->runJob(MaintenanceJob::class);
		$sweep = $runs->last(\OCA\NcTier\Service\SweepService::KIND);
		$audit = $runs->last(\OCA\NcTier\Service\AuditService::KIND);
		self::assertNotNull($sweep);
		self::assertNotNull($audit);
		unlink($this->storeDir . '/manifests/latest.txt');

		$this->runJob(MaintenanceJob::class);
		self::assertSame($sweep->id, $runs->last(\OCA\NcTier\Service\SweepService::KIND)?->id, 'No second sweep the same week');
		self::assertSame($audit->id, $runs->last(\OCA\NcTier\Service\AuditService::KIND)?->id, 'No second audit the same week');
		self::assertFileExists($this->storeDir . '/manifests/latest.txt', 'The manifest is written every day');

		$qb = Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->update('nctier_runs')->set('started_at', $qb->createNamedParameter(time() - 8 * 86400, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
			->where($qb->expr()->in('id', $qb->createNamedParameter([$sweep->id, $audit->id], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		$this->runJob(MaintenanceJob::class);
		self::assertNotSame($sweep->id, $runs->last(\OCA\NcTier\Service\SweepService::KIND)?->id, 'A week later it sweeps again');
		self::assertNotSame($audit->id, $runs->last(\OCA\NcTier\Service\AuditService::KIND)?->id, 'and audits again');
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
	 * A copy of a cold file is cold, and the manifest lists it under its own
	 * name: its index row records the modification time it has on disk,
	 * which is the time of the copy, as Nextcloud records it.
	 */
	public function testManifestListsCopiesOfColdFiles(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg');
		$this->loginAsUser($uid);
		sleep(1); // so that the copy's time differs from the original's
		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/copy.jpg');
		$this->logout();
		$this->assertPlaceholder($this->file($uid, 'copy.jpg'));

		Server::get(ManifestService::class)->write();
		$name = trim((string)file_get_contents($this->storeDir . '/manifests/latest.txt'));
		$lines = array_filter(explode("\n", (string)gzdecode((string)file_get_contents($this->storeDir . '/manifests/' . $name))));
		$paths = array_column(array_filter(array_map(static fn (string $line): array => json_decode($line, true), $lines), static fn (array $e): bool => $e['owner'] === $uid), 'path');
		sort($paths);
		self::assertSame(['files/a.jpg', 'files/copy.jpg'], $paths);
	}
}

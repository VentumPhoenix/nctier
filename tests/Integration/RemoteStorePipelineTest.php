<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use Aws\S3\S3Client;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Service\AuditService;
use OCA\NcTier\Service\Maintenance;
use OCA\NcTier\Service\ManifestService;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\StoreIdentity;
use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\Sftp\SftpStore;
use OCA\NcTier\Store\StoreConfig;
use OCA\NcTier\Tests\Integration\Support\SftpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use OCP\Server;

/**
 * The full pipeline (tier → read → recall → evict → sweep) over the real
 * network stores of dev/docker-compose.yml.
 */
final class RemoteStorePipelineTest extends IntegrationTestCase {
	/**
	 * @return array<string, array{string}>
	 */
	public static function stores(): array {
		return [
			'sftp with shell' => ['sftp-shell'],
			'sftp without shell' => ['sftp-jail'],
			's3' => ['s3'],
		];
	}

	#[DataProvider('stores')]
	public function testPipeline(string $kind): void {
		$this->useRemoteStore($kind);
		$uid = $this->createUser();
		$content = self::randomContent(3_000_000);
		$file = $this->writeFile($uid, 'Photos/remote.jpg', $content);
		$this->age($file);
		$entry = $this->cacheEntry($file);

		$this->tier();
		$file = $this->file($uid, 'Photos/remote.jpg');
		$this->assertPlaceholder($file);
		self::assertSame($entry, $this->cacheEntry($file));
		self::assertSame(hash('sha256', $content), hash('sha256', $file->getContent()));

		$handle = $file->fopen('r');
		self::assertSame(0, fseek($handle, 2_000_000));
		self::assertSame(hash('sha256', substr($content, 2_000_000, 50_000)), hash('sha256', (string)stream_get_contents($handle, 50_000)));
		fclose($handle);

		self::assertTrue(Server::get(RecallService::class)->recallFile($file->getId(), false)->isDone());
		$this->assertNotPlaceholder($this->file($uid, 'Photos/remote.jpg'));
		self::assertSame(hash('sha256', $content), hash_file('sha256', $this->physicalPath($this->file($uid, 'Photos/remote.jpg'))));

		[$sweep] = Server::get(Maintenance::class)->sweepAndCollect(true, true);
		self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());

		// The disaster-recovery manifest is written to every kind of store.
		self::assertGreaterThanOrEqual(1, Server::get(ManifestService::class)->write());
		$store = $this->stores->store();
		$latest = trim((string)$store->readFile('manifests/latest.txt'));
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}\.jsonl\.gz$/', $latest);
		$manifest = (string)gzdecode((string)$store->readFile('manifests/' . $latest));
		self::assertStringContainsString('"path":"files/Photos/remote.jpg"', $manifest);
		self::assertStringContainsString(hash('sha256', $content), $manifest);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function storesThatShowContent(): array {
		return [
			'sftp with shell' => ['sftp-shell'],
			's3' => ['s3'],
		];
	}

	/**
	 * Content changed on the NAS that keeps the size: the audit finds it, on
	 * SFTP with a hash the NAS computes, on S3 from the listing, which names
	 * the MD5 of every object uploaded in one part. Nothing is downloaded.
	 */
	#[DataProvider('storesThatShowContent')]
	public function testAuditFindsOtherContentOfTheSameSizeOnTheNas(string $kind): void {
		$root = $this->useRemoteStore($kind);
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$this->age($this->writeFile($uid, 'a.jpg', $content));
		$this->tier();
		$placeholder = $this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$other = $content;
		$other[1000] = chr(ord($other[1000]) ^ 0xff);
		$this->replaceObject($kind, $root, $placeholder->objectKey, $other);

		$report = Server::get(AuditService::class)->audit();

		self::assertCount(1, $report->problems, implode("\n", $report->problems));
		self::assertStringContainsString($placeholder->objectKey, $report->problems[0]);
		self::assertSame(ObjectState::MISSING, Server::get(ObjectRepository::class)->findByKey($placeholder->storeId, $placeholder->objectKey)?->state);
	}

	/**
	 * A NAS that does not hash an object (too slow for the time allowed, or
	 * it cannot read the file just now) says nothing about the content: the
	 * object is not taken for damaged, neither by the audit nor before an
	 * eviction, and is checked again the next time.
	 */
	public function testAnObjectTheNasDoesNotHashIsNotTakenForDamaged(): void {
		$root = $this->useRemoteStore('sftp-shell');
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$this->age($file);
		$this->uploadOnly();
		$object = $this->objectOfFile($file->getId());
		$sftp = SftpClient::connect('sftp-shell', 2222);
		self::assertTrue($sftp->login('nas', 'nas-password'));
		$path = $root . '/' . ObjectPaths::object($object->objectKey);
		self::assertNotFalse($sftp->chmod(0, $path), 'phpseclib returns the new mode');
		try {
			$report = Server::get(AuditService::class)->audit();
			self::assertSame([], $report->problems, implode("\n", $report->problems));
			self::assertSame(1, $report->contentUnchecked);

			$evictions = $this->evictOnly();
			self::assertCount(1, $evictions->errors, 'Not evicted, and said why');
			self::assertSame(ObjectState::PRESENT, Server::get(ObjectRepository::class)->find($object->id)?->state);
			self::assertSame(FileState::CACHED, Server::get(FileIndex::class)->get($file->getId())?->state, 'The file stays local');
		} finally {
			$sftp->chmod(0644, $path);
		}

		self::assertSame(1, Server::get(AuditService::class)->audit()->contentChecked);
		$this->evictOnly();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	/**
	 * Where the NAS does not hash objects and its listing shows no MD5 (SFTP
	 * without a shell), an object marked missing for its content does not
	 * come back for its size alone: the audit reads it back, and finds it
	 * again only once its content is right.
	 */
	public function testAnObjectMissingForItsContentComesBackOnlyWithTheRightContent(): void {
		$root = $this->useRemoteStore('sftp-jail');
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$this->age($this->writeFile($uid, 'a.jpg', $content));
		$this->tier();
		$placeholder = $this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$objects = Server::get(ObjectRepository::class);
		$object = $objects->findByKey($placeholder->storeId, $placeholder->objectKey);
		self::assertNotNull($object);
		// Changed on the NAS, its size kept, and found so by a read.
		$other = $content;
		$other[1000] = chr(ord($other[1000]) ^ 0xff);
		$this->replaceObject('sftp-jail', $root, $placeholder->objectKey, $other);
		self::assertTrue($objects->markMissing($object->id));

		$report = Server::get(AuditService::class)->audit();
		self::assertSame(0, $report->foundAgain, 'Not back for its size alone');
		self::assertSame(ObjectState::MISSING, $objects->find($object->id)?->state);

		// Restored, for example from a snapshot.
		$this->replaceObject('sftp-jail', $root, $placeholder->objectKey, $content);
		$report = Server::get(AuditService::class)->audit();
		self::assertSame(1, $report->foundAgain, implode("\n", $report->problems));
		self::assertSame(ObjectState::PRESENT, $objects->find($object->id)?->state);
	}

	private function replaceObject(string $kind, string $root, string $key, string $data): void {
		$path = ObjectPaths::object($key);
		if ($kind === 's3') {
			$this->s3Client()->putObject(['Bucket' => 'nctier-test', 'Key' => $root . '/' . $path, 'Body' => $data]);
			return;
		}
		$sftp = $kind === 'sftp-jail' ? SftpClient::connect('sftp-jail', 22) : SftpClient::connect('sftp-shell', 2222);
		self::assertTrue($sftp->login('nas', 'nas-password'));
		self::assertTrue($sftp->put($root . '/' . $path, $data));
	}

	/**
	 * @return string the store's root directory or key prefix
	 */
	private function useRemoteStore(string $kind): string {
		$root = 'pipeline-' . bin2hex(random_bytes(5));
		$config = match ($kind) {
			'sftp-shell' => new StoreConfig('sftp', ['host' => 'sftp-shell', 'port' => 2222, 'user' => 'nas', 'password' => 'nas-password',
				'hostKey' => SftpStore::probeHostKey('sftp-shell', 2222, 10), 'root' => $root]),
			'sftp-jail' => new StoreConfig('sftp', ['host' => 'sftp-jail', 'port' => 22, 'user' => 'nas', 'password' => 'nas-password',
				'hostKey' => SftpStore::probeHostKey('sftp-jail', 22, 10), 'root' => 'store/' . $root]),
			's3' => $this->s3Config($root),
		};
		$this->stores->saveConfig($config);
		$this->settings->setStoreId(null);
		Server::get(StoreIdentity::class)->initialize($this->stores->store());
		return $kind === 'sftp-jail' ? 'store/' . $root : $root;
	}

	private function s3Client(): S3Client {
		return new S3Client([
			'version' => '2006-03-01', 'region' => 'us-east-1', 'endpoint' => 'http://s3:9000', 'use_path_style_endpoint' => true,
			'credentials' => ['key' => 'nctier', 'secret' => 'nctier-secret'],
			'request_checksum_calculation' => 'when_required', 'response_checksum_validation' => 'when_required',
		]);
	}

	private function s3Config(string $prefix): StoreConfig {
		$client = $this->s3Client();
		if (!$client->doesBucketExistV2('nctier-test')) {
			$client->createBucket(['Bucket' => 'nctier-test']);
		}
		return new StoreConfig('s3', ['endpoint' => 'http://s3:9000', 'bucket' => 'nctier-test', 'prefix' => $prefix,
			'accessKey' => 'nctier', 'secretKey' => 'nctier-secret', 'pathStyle' => true, 'verifyTls' => false]);
	}
}

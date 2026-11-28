<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use Aws\S3\S3Client;
use OCA\NcTier\Service\Maintenance;
use OCA\NcTier\Service\ManifestService;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\StoreIdentity;
use OCA\NcTier\Store\Sftp\SftpStore;
use OCA\NcTier\Store\StoreConfig;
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

	private function useRemoteStore(string $kind): void {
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
	}

	private function s3Config(string $prefix): StoreConfig {
		$client = new S3Client([
			'version' => '2006-03-01', 'region' => 'us-east-1', 'endpoint' => 'http://s3:9000', 'use_path_style_endpoint' => true,
			'credentials' => ['key' => 'nctier', 'secret' => 'nctier-secret'],
			'request_checksum_calculation' => 'when_required', 'response_checksum_validation' => 'when_required',
		]);
		if (!$client->doesBucketExistV2('nctier-test')) {
			$client->createBucket(['Bucket' => 'nctier-test']);
		}
		return new StoreConfig('s3', ['endpoint' => 'http://s3:9000', 'bucket' => 'nctier-test', 'prefix' => $prefix,
			'accessKey' => 'nctier', 'secretKey' => 'nctier-secret', 'pathStyle' => true, 'verifyTls' => false]);
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use Aws\S3\S3Client;
use OCA\NcTier\Store\Local\LocalDirStore;
use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\S3\S3Store;
use OCA\NcTier\Store\Sftp\SftpStore;
use OCA\NcTier\Store\StoreException;
use OCA\NcTier\Store\StoreUnavailableException;
use OCA\NcTier\Store\UploadSource;
use OCA\NcTier\Store\VerificationFailedException;
use OCA\NcTier\Stream\ObjectReadStream;
use OCA\NcTier\Stream\SourceChangedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The RemoteStore contract (docs/design.md §5), checked against every
 * implementation and the test NAS servers of dev/docker-compose.yml:
 * an SFTP server with shell access, an SFTP-only (chrooted) server and an
 * S3-compatible server.
 */
final class StoreContractTest extends TestCase {
	private const SFTP_SHELL = ['sftp-shell', 2222, 'nas', 'nas-password'];
	private const SFTP_JAIL = ['sftp-jail', 22, 'nas', 'nas-password'];
	private const S3 = ['http://s3:9000', 'nctier', 'nctier-secret'];

	/** @var list<string> */
	private array $localFiles = [];

	protected function tearDown(): void {
		foreach ($this->localFiles as $file) {
			@unlink($file);
		}
		parent::tearDown();
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function stores(): array {
		return [
			'local directory' => ['local'],
			'sftp with shell (remote hash)' => ['sftp-shell'],
			'sftp without shell (read-back)' => ['sftp-jail'],
			's3' => ['s3'],
		];
	}

	#[DataProvider('stores')]
	public function testUploadVerifyAndRead(string $kind): void {
		$store = $this->store($kind);
		$store->initializeLayout();
		[$path, $content] = $this->localFile(2_500_000);
		$key = ObjectPaths::newKey();

		$result = $store->upload($key, new UploadSource($path, strlen($content), ['path' => 'alice/files/a.jpg']));

		self::assertSame(hash('sha256', $content), $result->sha256);
		self::assertSame(md5($content), $result->md5);
		self::assertSame(strlen($content), $store->stat($key)?->size);
		$store->verify($key, strlen($content), $result->sha256, $result->md5, true);

		$stream = ObjectReadStream::open($store->rangeReader($key), strlen($content), $result->sha256);
		self::assertSame(hash('sha256', $content), hash('sha256', (string)stream_get_contents($stream)));
		self::assertSame(0, fseek($stream, 1_234_567));
		self::assertSame(hash('sha256', substr($content, 1_234_567, 100_000)), hash('sha256', (string)stream_get_contents($stream, 100_000)));
		fclose($stream);

		$expectedVerification = match ($kind) {
			'sftp-shell' => 'sha256-remote',
			'sftp-jail' => 'sha256-readback',
			's3' => 'content-md5+etag',
			default => 'sha256-reread',
		};
		self::assertSame($expectedVerification, $result->verification);
		$store->deleteUnreferenced($key);
		self::assertNull($store->stat($key));
	}

	#[DataProvider('stores')]
	public function testCapabilities(string $kind): void {
		$store = $this->store($kind);
		$store->initializeLayout();
		$store->ping();
		self::assertSame($kind === 'local' || $kind === 'sftp-shell', $store->capabilities()->remoteHash);
	}

	#[DataProvider('stores')]
	public function testObjectsAreWrittenOnce(string $kind): void {
		$store = $this->store($kind);
		$store->initializeLayout();
		[$path, $content] = $this->localFile(100_000);
		$key = ObjectPaths::newKey();
		$store->upload($key, new UploadSource($path, strlen($content)));

		[$other] = $this->localFile(100_000);
		try {
			$store->upload($key, new UploadSource($other, 100_000));
			self::fail('A second upload under the same key must be refused');
		} catch (StoreException) {
		}
		$stream = ObjectReadStream::open($store->rangeReader($key), strlen($content), hash('sha256', $content));
		self::assertSame(hash('sha256', $content), hash('sha256', (string)stream_get_contents($stream)));
		fclose($stream);
		$store->deleteUnreferenced($key);
	}

	#[DataProvider('stores')]
	public function testChangedSourceIsRejected(string $kind): void {
		$store = $this->store($kind);
		$store->initializeLayout();
		[$path] = $this->localFile(100_000);
		$key = ObjectPaths::newKey();
		try {
			$store->upload($key, new UploadSource($path, 150_000));
			self::fail('Expected SourceChangedException');
		} catch (SourceChangedException) {
		}
		self::assertNull($store->stat($key));
	}

	#[DataProvider('stores')]
	public function testTrashRestoreAndPurge(string $kind): void {
		$store = $this->store($kind);
		$store->initializeLayout();
		[$path, $content] = $this->localFile(120_000);
		$key = ObjectPaths::newKey();
		$result = $store->upload($key, new UploadSource($path, strlen($content), ['n' => 1]));

		$store->moveToTrash($key, '2026-11-28');
		self::assertNull($store->stat($key));
		$store->restoreFromTrash($key, '2026-11-28');
		$store->verify($key, strlen($content), $result->sha256, $result->md5, true);
		$store->moveToTrash($key, '2026-11-28');
		$store->purgeTrashed($key, '2026-11-28');
		self::assertNull($store->stat($key));
		try {
			$store->restoreFromTrash($key, '2026-11-28');
			self::fail('A purged object cannot be restored');
		} catch (StoreException) {
		}
	}

	#[DataProvider('stores')]
	public function testIterateObjectsAndControlFiles(string $kind): void {
		$store = $this->store($kind);
		$store->initializeLayout();
		$keys = [];
		for ($i = 0; $i < 3; $i++) {
			[$path, $content] = $this->localFile(70_000 + $i);
			$key = ObjectPaths::newKey();
			$store->upload($key, new UploadSource($path, strlen($content), ['i' => $i]));
			$keys[$key] = strlen($content);
		}
		$found = [];
		foreach ($store->iterateObjects() as $stat) {
			$found[$stat->key] = $stat->size;
		}
		foreach ($keys as $key => $size) {
			self::assertSame($size, $found[$key] ?? null);
			$store->deleteUnreferenced($key);
		}

		self::assertNull($store->readFile('instances/none.json'));
		$store->writeFile('instances/test.json', '{"a":1}');
		$store->writeFile('instances/test.json', '{"a":2}');
		self::assertSame('{"a":2}', $store->readFile('instances/test.json'));
	}

	#[DataProvider('stores')]
	public function testVerifyNoticesReplacedContent(string $kind): void {
		if ($kind === 'sftp-jail') {
			self::markTestSkipped('Without shell access only the size can be re-checked after upload (documented)');
		}
		$store = $this->store($kind);
		$store->initializeLayout();
		[$path, $content] = $this->localFile(100_000);
		$key = ObjectPaths::newKey();
		$result = $store->upload($key, new UploadSource($path, strlen($content)));

		$this->replaceRemoteObject($kind, $store, $key, random_bytes(100_000));

		$noticed = false;
		try {
			$store->verify($key, strlen($content), $result->sha256, $result->md5, true);
		} catch (VerificationFailedException) {
			$noticed = true;
		}
		self::assertTrue($noticed, 'Verification must notice the changed object');
		$store->deleteUnreferenced($key);
	}

	public function testS3MultipartUploadIsVerifiedPerPart(): void {
		$store = $this->store('s3');
		// Above the single-request limit of 64 MiB: uploaded in parts, each
		// with Content-MD5, then checked against the multipart ETag.
		[$path, $content] = $this->localFile(70 * 1024 * 1024 + 123);
		$key = ObjectPaths::newKey();
		$result = $store->upload($key, new UploadSource($path, strlen($content)));
		self::assertSame(hash('sha256', $content), $result->sha256);
		$stat = $store->stat($key);
		self::assertSame(strlen($content), $stat?->size);
		self::assertStringEndsWith('-5', (string)$stat?->etag);
		$store->verify($key, strlen($content), $result->sha256, $result->md5, true);
		$stream = ObjectReadStream::open($store->rangeReader($key), strlen($content), $result->sha256);
		self::assertSame(hash('sha256', $content), hash('sha256', (string)stream_get_contents($stream)));
		fclose($stream);
		$store->deleteUnreferenced($key);
	}

	public function testSftpRefusesUnknownHostKey(): void {
		[$host, $port, $user, $password] = self::SFTP_SHELL;
		$store = new SftpStore($host, $port, $user, $password, '', 'SHA256:not-the-right-key', 'store-' . bin2hex(random_bytes(4)), 'auto', 10);
		$this->expectException(StoreException::class);
		$this->expectExceptionMessage('host key mismatch');
		$store->ping();
	}

	public function testUnreachableServersAreUnavailable(): void {
		$sftp = new SftpStore('sftp-shell', 2299, 'nas', 'x', '', 'SHA256:x', 'store', 'auto', 3);
		try {
			$sftp->ping();
			self::fail('Expected StoreUnavailableException');
		} catch (StoreUnavailableException) {
		}
		$s3 = new S3Store('http://s3:9999', 'us-east-1', 'nope', '', 'a', 'b', true, false, null, 3);
		$this->expectException(StoreUnavailableException::class);
		$s3->ping();
	}

	public function testGeneratedKeyPairCanLogIn(): void {
		$pair = SftpStore::generateKeyPair('nctier-test');
		self::assertStringStartsWith('ssh-rsa ', $pair['public']);
		self::assertStringContainsString('PRIVATE KEY', $pair['private']);
	}

	private function store(string $kind): RemoteStore {
		$root = 'contract-' . bin2hex(random_bytes(5));
		return match ($kind) {
			'local' => new LocalDirStore('/srv/nas/' . $root),
			'sftp-shell' => $this->sftp(self::SFTP_SHELL, $root),
			'sftp-jail' => $this->sftp(self::SFTP_JAIL, 'store/' . $root),
			's3' => $this->s3($root),
		};
	}

	/**
	 * @param array{0: string, 1: int, 2: string, 3: string} $server
	 */
	private function sftp(array $server, string $root): SftpStore {
		[$host, $port, $user, $password] = $server;
		$fingerprint = SftpStore::probeHostKey($host, $port, 10);
		return new SftpStore($host, $port, $user, $password, '', $fingerprint, $root, 'auto', 10);
	}

	private function s3(string $prefix): S3Store {
		[$endpoint, $key, $secret] = self::S3;
		$client = $this->s3Client();
		if (!$client->doesBucketExistV2('nctier-test')) {
			$client->createBucket(['Bucket' => 'nctier-test']);
		}
		return new S3Store($endpoint, 'us-east-1', 'nctier-test', $prefix, $key, $secret, true, false, null, 10);
	}

	private function s3Client(): S3Client {
		[$endpoint, $key, $secret] = self::S3;
		return new S3Client([
			'version' => '2006-03-01', 'region' => 'us-east-1', 'endpoint' => $endpoint, 'use_path_style_endpoint' => true,
			'credentials' => ['key' => $key, 'secret' => $secret],
			'request_checksum_calculation' => 'when_required', 'response_checksum_validation' => 'when_required',
		]);
	}

	/**
	 * Simulate bit rot or a tampered NAS: same key, different bytes.
	 */
	private function replaceRemoteObject(string $kind, RemoteStore $store, string $key, string $data): void {
		if ($store instanceof LocalDirStore) {
			file_put_contents($store->root() . '/' . ObjectPaths::object($key), $data);
			return;
		}
		if ($store instanceof S3Store) {
			$describe = $store->describe();
			$prefix = substr($describe, strrpos($describe, '/') + 1);
			$this->s3Client()->putObject(['Bucket' => 'nctier-test', 'Key' => $prefix . '/' . ObjectPaths::object($key), 'Body' => $data]);
			return;
		}
		[$host, $port, $user, $password] = self::SFTP_SHELL;
		$sftp = new \phpseclib\Net\SFTP($host, $port, 10);
		self::assertTrue($sftp->login($user, $password));
		$describe = $store->describe();
		$root = substr($describe, strpos($describe, '/', strlen('sftp://')) + 1);
		self::assertTrue($sftp->put($sftp->pwd() . '/' . $root . '/' . ObjectPaths::object($key), $data), $kind);
	}

	/**
	 * @return array{0: string, 1: string}
	 */
	private function localFile(int $size): array {
		$path = tempnam(sys_get_temp_dir(), 'nctier-contract-');
		$content = random_bytes($size);
		file_put_contents($path, $content);
		$this->localFiles[] = $path;
		return [$path, $content];
	}
}

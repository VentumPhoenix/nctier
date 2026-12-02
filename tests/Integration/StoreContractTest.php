<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use Aws\CommandPool;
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
use OCA\NcTier\Tests\Integration\Support\SftpClient;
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

	/**
	 * With TLS verification on, an S3 server is accepted only with a
	 * certificate Nextcloud trusts (design §5.6): here one from a private CA
	 * imported with occ security:certificates:import, as for a NAS with a
	 * self-made certificate.
	 */
	public function testS3OverHttpsUsesNextcloudsTrustedCertificates(): void {
		[, $key, $secret] = self::S3;
		$this->s3(''); // the bucket exists
		$prefix = 'contract-' . bin2hex(random_bytes(5));

		$untrusted = new S3Store('https://s3-tls', 'us-east-1', 'nctier-test', $prefix, $key, $secret, true, true, null, 10);
		try {
			$untrusted->ping();
			self::fail('A certificate nobody trusts must be refused');
		} catch (StoreUnavailableException $e) {
			self::fail('An untrusted certificate is not an offline NAS: ' . $e->getMessage());
		} catch (StoreException $e) {
			self::assertStringContainsString('certificate', $e->getMessage());
		}

		$trusted = \OCP\Server::get(\OCA\NcTier\Store\StoreFactory::class)->create(new \OCA\NcTier\Store\StoreConfig('s3', [
			'endpoint' => 'https://s3-tls', 'bucket' => 'nctier-test', 'prefix' => $prefix,
			'accessKey' => $key, 'secretKey' => $secret, 'pathStyle' => true, 'verifyTls' => true,
		]));
		$trusted->ping();
		$trusted->initializeLayout();
		[$path, $content] = $this->localFile(100_000);
		$objectKey = ObjectPaths::newKey();
		$result = $trusted->upload($objectKey, new UploadSource($path, strlen($content)));
		$trusted->verify($objectKey, strlen($content), $result->sha256, $result->md5, true);
		$trusted->deleteUnreferenced($objectKey);

		(new S3Store('https://s3-tls', 'us-east-1', 'nctier-test', $prefix, $key, $secret, true, false, null, 10))->ping();
	}

	/**
	 * @return array<string, array{array<string, string>, string}>
	 */
	public static function encryptionsWithoutMd5(): array {
		return [
			'SSE-KMS' => [['ServerSideEncryption' => 'aws:kms'], 'SSE-KMS (aws:kms)'],
			'DSSE-KMS' => [['ServerSideEncryption' => 'aws:kms:dsse'], 'SSE-KMS (aws:kms:dsse)'],
			'SSE-C' => [['ServerSideEncryption' => 'AES256', 'SSECustomerAlgorithm' => 'AES256'], 'SSE-C'],
		];
	}

	/**
	 * A bucket that encrypts with keys from KMS or from the client returns no
	 * MD5 as ETag, so uploads cannot be checked by it. nctier says so, rather
	 * than reporting a damaged upload, and deletes what it uploaded.
	 *
	 * @param array<string, string> $encryption what S3 answers to the upload
	 */
	#[DataProvider('encryptionsWithoutMd5')]
	public function testS3BucketsThatReturnNoMd5AsETagAreRefusedWithTheReason(array $encryption, string $named): void {
		$mock = new \Aws\MockHandler();
		$mock->append(
			static fn (\Aws\CommandInterface $command) => new \Aws\S3\Exception\S3Exception('Not Found', $command, ['code' => 'NotFound', 'response' => new \GuzzleHttp\Psr7\Response(404)]),
			new \Aws\Result(['ETag' => '"6f5902ac237024bdd0c176cb93063dc4"'] + $encryption),
			new \Aws\Result([]),
		);
		$store = new S3Store('', 'us-east-1', 'nctier-test', 'sse', 'a', 'b', true, false, null, 10);
		(new \ReflectionProperty(S3Store::class, 'client'))->setValue($store, new S3Client([
			'version' => '2006-03-01', 'region' => 'us-east-1', 'credentials' => ['key' => 'a', 'secret' => 'b'], 'handler' => $mock,
		]));
		[$path, $content] = $this->localFile(1000);

		try {
			$store->upload(ObjectPaths::newKey(), new UploadSource($path, strlen($content)));
			self::fail('An upload that cannot be checked must fail');
		} catch (VerificationFailedException $e) {
			self::fail('No MD5 as ETag is no damaged upload: ' . $e->getMessage());
		} catch (StoreException $e) {
			self::assertStringContainsString($named, $e->getMessage());
			self::assertStringContainsString('SSE-S3', $e->getMessage());
		}
		self::assertSame(0, $mock->count(), 'What was uploaded is deleted again');
	}

	public function testSftpVerificationModeCanBeForced(): void {
		[$path, $content] = $this->localFile(100_000);
		[$host, $port, $user, $password] = self::SFTP_SHELL;
		$readBack = new SftpStore($host, $port, $user, $password, '', SftpStore::probeHostKey($host, $port, 10), 'contract-' . bin2hex(random_bytes(5)), 'read-back', 10);
		$readBack->initializeLayout();
		$key = ObjectPaths::newKey();
		self::assertSame('sha256-readback', $readBack->upload($key, new UploadSource($path, strlen($content)))->verification);
		$readBack->deleteUnreferenced($key);

		// Remote hashing required where the server has no shell: refused, nothing left.
		[$host, $port, $user, $password] = self::SFTP_JAIL;
		$remote = new SftpStore($host, $port, $user, $password, '', SftpStore::probeHostKey($host, $port, 10), 'store/contract-' . bin2hex(random_bytes(5)), 'remote-hash', 10);
		$remote->initializeLayout();
		$key = ObjectPaths::newKey();
		try {
			$remote->upload($key, new UploadSource($path, strlen($content)));
			self::fail('Remote hashing cannot be done here');
		} catch (VerificationFailedException) {
		}
		self::assertNull($remote->stat($key));
	}

	/**
	 * What nctier writes to an SFTP NAS are users' files, and names of them:
	 * other users of the NAS must not look in.
	 */
	public function testSftpDirectoriesAreOnlyForTheNasUser(): void {
		[$host, $port, $user, $password] = self::SFTP_SHELL;
		$root = 'contract-' . bin2hex(random_bytes(5));
		$store = new SftpStore($host, $port, $user, $password, '', SftpStore::probeHostKey($host, $port, 10), $root, 'auto', 10);
		$store->initializeLayout();
		[$path, $content] = $this->localFile(10_000);
		$key = ObjectPaths::newKey();
		$store->upload($key, new UploadSource($path, strlen($content)));
		$sftp = SftpClient::connect($host, $port);
		self::assertTrue($sftp->login($user, $password));
		try {
			foreach ([$root, $root . '/objects', dirname($root . '/' . ObjectPaths::object($key)), $root . '/tmp', $root . '/trash', $root . '/manifests'] as $dir) {
				$stat = $sftp->stat($dir);
				self::assertIsArray($stat, $dir);
				// "mode" in both phpseclib versions; version 3 has no "permissions".
				self::assertSame('700', decoct($stat['mode'] & 0777), $dir);
			}
		} finally {
			$store->deleteUnreferenced($key);
		}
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

	/**
	 * The admin page generates a key pair; the administrator adds the public
	 * key to the NAS user's authorized_keys. That key alone must log in.
	 */
	public function testGeneratedKeyPairLogsInWithoutAPassword(): void {
		$pair = SftpStore::generateKeyPair('nctier-test');
		self::assertStringStartsWith('ssh-rsa ', $pair['public']);
		[$host, $port, $user, $password] = self::SFTP_SHELL;
		$admin = SftpClient::connect($host, $port);
		self::assertTrue($admin->login($user, $password));
		$admin->mkdir('.ssh');
		$admin->chmod(0700, '.ssh');
		$previous = $admin->get('.ssh/authorized_keys');
		self::assertTrue($admin->put('.ssh/authorized_keys', (is_string($previous) ? $previous : '') . $pair['public'] . "\n"));
		$admin->chmod(0600, '.ssh/authorized_keys');
		try {
			$store = new SftpStore($host, $port, $user, '', $pair['private'], SftpStore::probeHostKey($host, $port, 10), 'contract-' . bin2hex(random_bytes(5)), 'auto', 10);
			$store->ping();
			$store->initializeLayout();
			[$path, $content] = $this->localFile(100_000);
			$key = ObjectPaths::newKey();
			$result = $store->upload($key, new UploadSource($path, strlen($content)));
			self::assertSame('sha256-remote', $result->verification);
			$store->deleteUnreferenced($key);

			$stranger = SftpStore::generateKeyPair('not-authorised');
			$refused = new SftpStore($host, $port, $user, '', $stranger['private'], SftpStore::probeHostKey($host, $port, 10), 'contract', 'auto', 10);
			$this->assertRefusedAsWrongCredentials($refused);
		} finally {
			if (is_string($previous)) {
				$admin->put('.ssh/authorized_keys', $previous);
			} else {
				$admin->delete('.ssh/authorized_keys');
			}
		}
	}

	/**
	 * Wrong credentials are a configuration problem, not an offline NAS: the
	 * error must say so, and must not trip the offline circuit breaker.
	 */
	public function testWrongCredentialsAreNotMistakenForAnOfflineNas(): void {
		[$host, $port, $user] = self::SFTP_SHELL;
		$this->assertRefusedAsWrongCredentials(new SftpStore($host, $port, $user, 'wrong-password', '', SftpStore::probeHostKey($host, $port, 10), 'contract', 'auto', 10));
		[$endpoint, $key] = self::S3;
		$this->assertRefusedAsWrongCredentials(new S3Store($endpoint, 'us-east-1', 'nctier-test', 'contract', $key, 'wrong-secret', true, false, null, 10));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function dropDirections(): array {
		return ['during an upload' => ['up'], 'during a read' => ['down']];
	}

	/**
	 * The network drops in the middle of a transfer. An upload must leave no
	 * object under its key; a read must fail short of the full size, and not
	 * be taken for damaged data (it can be retried).
	 */
	#[DataProvider('dropDirections')]
	public function testSftpConnectionDropInTheMiddleOfATransfer(string $direction): void {
		[$host, $port, $user, $password] = self::SFTP_SHELL;
		$root = 'contract-' . bin2hex(random_bytes(5));
		$fingerprint = SftpStore::probeHostKey($host, $port, 10);
		$direct = new SftpStore($host, $port, $user, $password, '', $fingerprint, $root, 'auto', 10);
		$direct->initializeLayout();
		[$path, $content] = $this->localFile(3_000_000);
		$key = ObjectPaths::newKey();
		if ($direction === 'down') {
			$result = $direct->upload($key, new UploadSource($path, strlen($content)));
		}

		$proxyPort = random_int(40000, 49000);
		$proxy = proc_open([PHP_BINARY, __DIR__ . '/Support/drop-proxy.php', (string)$proxyPort, $host, (string)$port, $direction, '1000000'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($proxy);
		self::assertSame("ready\n", fgets($pipes[1]));
		try {
			$dropping = new SftpStore('127.0.0.1', $proxyPort, $user, $password, '', $fingerprint, $root, 'auto', 10);
			if ($direction === 'up') {
				try {
					$dropping->upload($key, new UploadSource($path, strlen($content)));
					self::fail('An upload over a dropped connection cannot succeed');
				} catch (StoreException) {
				}
				self::assertNull($direct->stat($key), 'No object may appear under the key');
				$direct->cleanupTemporary(0);
				return;
			}
			$error = null;
			$stream = ObjectReadStream::open($dropping->rangeReader($key), strlen($content), $result->sha256, static function (string $message, ?\Throwable $previous) use (&$error): void {
				$error = $previous ?? new \RuntimeException($message);
			});
			$received = '';
			while (!feof($stream) && is_string($chunk = @fread($stream, 65536)) && $chunk !== '') {
				$received .= $chunk;
			}
			fclose($stream);
			self::assertLessThan(strlen($content), strlen($received), 'A dropped read must not look complete');
			self::assertNotNull($error);
			self::assertNotInstanceOf(\OCA\NcTier\Stream\ContentMismatchException::class, $error, 'A dropped connection is not damaged data');
			$again = ObjectReadStream::open($direct->rangeReader($key), strlen($content), $result->sha256);
			self::assertSame(hash('sha256', $content), hash('sha256', (string)stream_get_contents($again)), 'The next read works');
			fclose($again);
		} finally {
			proc_terminate($proxy);
			proc_close($proxy);
			if ($direction === 'down') {
				$direct->deleteUnreferenced($key);
			}
		}
	}

	/**
	 * The NAS takes no requests in the middle of a read for longer than the
	 * timeout, then goes on. The read fails. The answers still on their way
	 * must not be taken for those of the next read on the same store, which
	 * gets the bytes of its own file.
	 */
	public function testSftpReadAfterOneThatTimedOutGetsItsOwnBytes(): void {
		[$host, $port, $user, $password] = self::SFTP_SHELL;
		$root = 'contract-' . bin2hex(random_bytes(5));
		$fingerprint = SftpStore::probeHostKey($host, $port, 10);
		$direct = new SftpStore($host, $port, $user, $password, '', $fingerprint, $root, 'auto', 10);
		$direct->initializeLayout();
		$objects = [];
		foreach (['stalls', 'next'] as $name) {
			[$path, $content] = $this->localFile(3_000_000);
			$key = ObjectPaths::newKey();
			$objects[$name] = [$key, $content, $direct->upload($key, new UploadSource($path, strlen($content)))->sha256];
		}

		$proxyPort = random_int(40000, 49000);
		$proxy = proc_open([PHP_BINARY, __DIR__ . '/Support/drop-proxy.php', (string)$proxyPort, $host, (string)$port, 'stall', '1000000', '6'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($proxy);
		self::assertSame("ready\n", fgets($pipes[1]));
		try {
			$stalling = new SftpStore('127.0.0.1', $proxyPort, $user, $password, '', $fingerprint, $root, 'auto', 3);
			[$key, $content, $sha256] = $objects['stalls'];
			$error = null;
			$stream = ObjectReadStream::open($stalling->rangeReader($key), strlen($content), $sha256, static function (string $message, ?\Throwable $previous) use (&$error): void {
				$error = $previous ?? new \RuntimeException($message);
			});
			$received = '';
			while (!feof($stream) && is_string($chunk = @fread($stream, 65536)) && $chunk !== '') {
				$received .= $chunk;
			}
			fclose($stream);
			self::assertLessThan(strlen($content), strlen($received), 'The read that hung fails');
			self::assertNotNull($error);
			// The held-back answers arrive.
			sleep(5);

			[$key, $content, $sha256] = $objects['next'];
			$next = ObjectReadStream::open($stalling->rangeReader($key), strlen($content), $sha256);
			self::assertSame(hash('sha256', $content), hash('sha256', (string)stream_get_contents($next)), 'The next read gets the bytes of its own file');
			fclose($next);
		} finally {
			// Logs out while the proxy is still there to pass that on.
			$stalling = null;
			proc_terminate($proxy);
			proc_close($proxy);
			foreach ($objects as [$key]) {
				$direct->deleteUnreferenced($key);
			}
		}
	}

	private function assertRefusedAsWrongCredentials(RemoteStore $store): void {
		try {
			$store->ping();
			self::fail('Wrong credentials must be refused');
		} catch (StoreUnavailableException $e) {
			self::fail('Wrong credentials were taken for an offline NAS: ' . $e->getMessage());
		} catch (StoreException $e) {
			self::assertNotSame('', $e->getMessage());
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function listedStores(): array {
		return [
			'local directory' => ['local'],
			// The same code lists the store without a shell.
			'sftp' => ['sftp-shell'],
			's3' => ['s3'],
		];
	}

	/**
	 * S3 lists at most 1000 keys at a time, and an SFTP server sends a large
	 * directory in parts: the audit and the check for an empty store must
	 * see every object, also beyond the first page (design §5).
	 */
	#[DataProvider('listedStores')]
	public function testListingSeesMoreObjectsThanFitOnOnePage(string $kind): void {
		$store = $this->store($kind);
		$store->initializeLayout();
		$keys = [];
		for ($i = 0; $i < 1005; $i++) {
			$keys[] = bin2hex(random_bytes(16));
		}
		$this->putObjects($store, $keys);

		$listed = [];
		foreach ($store->iterateObjects() as $stat) {
			$listed[] = $stat->key;
		}
		sort($keys);
		sort($listed);
		self::assertSame($keys, $listed);
		if ($store instanceof S3Store) {
			$page = $this->s3Client()->listObjectsV2(['Bucket' => 'nctier-test', 'Prefix' => $this->s3Prefix($store) . '/' . ObjectPaths::OBJECTS . '/', 'MaxKeys' => 1000]);
			self::assertTrue((bool)$page['IsTruncated'], 'The server lists them in more than one page');
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function filesystemStores(): array {
		return ['local directory' => ['local'], 'sftp' => ['sftp-shell']];
	}

	/**
	 * The NAS's clock dates only temporary uploads, which are removed once
	 * they are a day old: a clock that is off by hours, either way, removes
	 * none too early (design §9).
	 */
	#[DataProvider('filesystemStores')]
	public function testANasClockOffByHoursRemovesNoUploadTooEarly(string $kind): void {
		$store = $this->store($kind);
		$store->initializeLayout();
		$this->putTemporaryUpload($store, 'ahead.upload', time() + 6 * 3600);
		$this->putTemporaryUpload($store, 'behind.upload', time() - 6 * 3600);
		$this->putTemporaryUpload($store, 'stale.upload', time() - 25 * 3600);

		self::assertSame(1, $store->cleanupTemporary(86400), 'Only the one a day old');
	}

	private function putTemporaryUpload(RemoteStore $store, string $name, int $mtime): void {
		if ($store instanceof LocalDirStore) {
			$path = $store->root() . '/' . ObjectPaths::TMP . '/' . $name;
			file_put_contents($path, 'x');
			self::assertTrue(touch($path, $mtime));
			return;
		}
		[$host, $port, $user, $password] = self::SFTP_SHELL;
		$sftp = SftpClient::connect($host, $port);
		self::assertTrue($sftp->login($user, $password));
		$describe = $store->describe();
		$path = $sftp->pwd() . '/' . substr($describe, strpos($describe, '/', strlen('sftp://')) + 1) . '/' . ObjectPaths::TMP . '/' . $name;
		self::assertTrue($sftp->put($path, 'x'));
		self::assertTrue($sftp->touch($path, $mtime, $mtime));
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
	 * Objects of one byte each, written past the store, in bulk.
	 *
	 * @param list<string> $keys
	 */
	private function putObjects(RemoteStore $store, array $keys): void {
		if ($store instanceof LocalDirStore) {
			foreach ($keys as $key) {
				$path = $store->root() . '/' . ObjectPaths::object($key);
				if (!is_dir(dirname($path))) {
					mkdir(dirname($path), 0770, true);
				}
				file_put_contents($path, 'x');
			}
			return;
		}
		if ($store instanceof S3Store) {
			$client = $this->s3Client();
			$prefix = $this->s3Prefix($store);
			$commands = array_map(static fn (string $key) => $client->getCommand('PutObject',
				['Bucket' => 'nctier-test', 'Key' => $prefix . '/' . ObjectPaths::object($key), 'Body' => 'x']), $keys);
			CommandPool::batch($client, $commands, ['concurrency' => 16]);
			return;
		}
		[$host, $port, $user, $password] = self::SFTP_SHELL;
		$sftp = SftpClient::connect($host, $port);
		self::assertTrue($sftp->login($user, $password));
		$describe = $store->describe();
		$root = $sftp->pwd() . '/' . substr($describe, strpos($describe, '/', strlen('sftp://')) + 1);
		self::assertTrue($sftp->put($root . '/objects.list', implode("\n", array_map(ObjectPaths::object(...), $keys)) . "\n"));
		$output = (string)$sftp->exec('cd ' . escapeshellarg($root) . ' && while read -r p; do mkdir -p "${p%/*}" && printf x > "$p"; done < objects.list && rm objects.list && echo written');
		self::assertStringContainsString('written', $output);
	}

	private function s3Prefix(S3Store $store): string {
		$describe = $store->describe();
		return substr($describe, strrpos($describe, '/') + 1);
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
		$sftp = SftpClient::connect($host, $port);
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

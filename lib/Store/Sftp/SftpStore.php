<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store\Sftp;

use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\ObjectStat;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\StoreCapabilities;
use OCA\NcTier\Store\StoreException;
use OCA\NcTier\Store\StoreUnavailableException;
use OCA\NcTier\Store\UploadResult;
use OCA\NcTier\Store\UploadSource;
use OCA\NcTier\Store\VerificationFailedException;
use OCA\NcTier\Stream\HashingReader;
use OCA\NcTier\Stream\RangeReader;

/**
 * Store on an SFTP server (TrueNAS, any Linux/BSD box with OpenSSH).
 *
 * Uploads go to tmp/, are verified (remote SHA-256 via SSH exec where the
 * account has a shell, otherwise by reading the file back) and only then
 * renamed into objects/. SFTP's rename refuses to overwrite an existing file,
 * which enforces write-once objects (design §5.3).
 */
final class SftpStore implements RemoteStore {
	/**
	 * Bytes per second that a NAS hashes at the least: a hash reads the whole
	 * object from its disks, so the time allowed for it grows with the size.
	 */
	private const SLOWEST_HASH_RATE = 10 * 1024 * 1024;

	private ?SftpSession $sftp = null;
	private ?string $rootPath = null;
	/** null = not detected yet, '' = not available, otherwise the hash command */
	private ?string $hashCommand = null;
	/** @var array<string, true> */
	private array $knownDirs = [];

	public function __construct(
		private readonly string $host,
		private readonly int $port,
		private readonly string $user,
		private readonly string $password,
		private readonly string $privateKey,
		private readonly string $hostKeyFingerprint,
		private readonly string $root,
		private readonly string $verifyMode,
		private readonly int $timeout,
	) {
		if (!in_array($verifyMode, ['auto', 'remote-hash', 'read-back'], true)) {
			throw new \InvalidArgumentException('verify must be auto, remote-hash or read-back');
		}
	}

	/**
	 * Fingerprint of the server's host key, for trust-on-first-use.
	 */
	public static function probeHostKey(string $host, int $port, int $timeout): string {
		$ssh = SftpSession::create($host, $port, $timeout);
		$key = $ssh->getServerPublicHostKey();
		if (!is_string($key)) {
			throw new StoreUnavailableException(self::cannotConnect($host, $port, $ssh->failure()));
		}
		$ssh->disconnect();
		return self::fingerprint($key);
	}

	/**
	 * An RSA key pair: the private key in PEM, the public key in the format of
	 * authorized_keys.
	 *
	 * @return array{private: string, public: string}
	 */
	public static function generateKeyPair(string $comment): array {
		$resource = openssl_pkey_new(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$details = $resource === false ? false : openssl_pkey_get_details($resource);
		if ($resource === false || !is_array($details) || !isset($details['rsa']['n'], $details['rsa']['e'])
			|| !openssl_pkey_export($resource, $private)) {
			throw new \RuntimeException('Cannot generate an RSA key pair with OpenSSL');
		}
		// RFC 4253, 6.6: string "ssh-rsa", mpint e, mpint n.
		$string = static fn (string $bytes): string => pack('N', strlen($bytes)) . $bytes;
		$mpint = static fn (string $bytes): string => $string((ord($bytes[0]) & 0x80) !== 0 ? "\0" . $bytes : $bytes);
		$blob = $string('ssh-rsa') . $mpint($details['rsa']['e']) . $mpint($details['rsa']['n']);
		return ['private' => $private, 'public' => 'ssh-rsa ' . base64_encode($blob) . ' ' . $comment];
	}

	private static function cannotConnect(string $host, int $port, string $reason): string {
		$message = sprintf('Cannot connect to %s:%d', $host, $port) . ($reason === '' ? '' : ': ' . $reason);
		if (str_contains($reason, 'Connection closed by server')) {
			// OpenSSH's PerSourcePenalties, on by default since 9.8.
			$message .= '. OpenSSH 9.8 and later refuse connections for a while after failed logins from the same address: check the credentials, then wait a few minutes.';
		}
		return $message;
	}

	public static function fingerprint(string $hostKey): string {
		$parts = explode(' ', trim($hostKey));
		$blob = base64_decode($parts[1] ?? '', true);
		if ($blob === false || $blob === '') {
			throw new StoreException('Unexpected host key format');
		}
		return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
	}

	public function type(): string {
		return 'sftp';
	}

	public function describe(): string {
		return sprintf('sftp://%s@%s:%d%s', $this->user, $this->host, $this->port, $this->root === '' ? '' : '/' . ltrim($this->root, '/'));
	}

	public function ping(): void {
		$sftp = $this->connection();
		if ($sftp->pwd() === false) {
			$this->drop();
			throw new StoreUnavailableException('SFTP session is not usable');
		}
	}

	public function capabilities(): StoreCapabilities {
		$command = $this->hashCommand();
		return $command === ''
			? new StoreCapabilities(false, 'SHA-256 of a full read-back (no shell access for remote hashing)')
			: new StoreCapabilities(true, 'SHA-256 computed on the server (' . $command . ')');
	}

	public function readFile(string $relativePath): ?string {
		ObjectPaths::assertRelative($relativePath);
		$sftp = $this->connection();
		$path = $this->path($relativePath);
		$stat = $sftp->stat($path);
		if ($stat === false) {
			$this->assertConnected();
			return null;
		}
		$data = $sftp->get($path);
		if (!is_string($data)) {
			throw new StoreException('Cannot read ' . $relativePath . ': ' . $this->lastError());
		}
		return $data;
	}

	public function writeFile(string $relativePath, string $data): void {
		ObjectPaths::assertRelative($relativePath);
		$sftp = $this->connection();
		$path = $this->path($relativePath);
		$this->ensureDir(dirname($path));
		$temp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
		if (!$sftp->put($temp, $data)) {
			throw new StoreException('Cannot write ' . $relativePath . ': ' . $this->lastError());
		}
		// SFTP rename does not replace existing files; control files are small
		// and readers treat a briefly missing file as "not ok", which is safe.
		if ($sftp->stat($path) !== false && !$sftp->delete($path, false)) {
			$sftp->delete($temp, false);
			throw new StoreException('Cannot replace ' . $relativePath);
		}
		if (!$sftp->rename($temp, $path)) {
			throw new StoreException('Cannot move ' . $relativePath . ' into place: ' . $this->lastError());
		}
	}

	public function listRoot(): array {
		$sftp = $this->connection();
		$entries = $sftp->nlist($this->rootPath());
		if ($entries === false) {
			$this->assertConnected();
			return [];
		}
		return array_values(array_filter($entries, static fn ($e): bool => $e !== '.' && $e !== '..'));
	}

	public function initializeLayout(): void {
		foreach ([ObjectPaths::OBJECTS, ObjectPaths::TMP, ObjectPaths::TRASH, ObjectPaths::MANIFESTS, ObjectPaths::INSTANCES] as $dir) {
			$this->ensureDir($this->path($dir));
		}
	}

	public function upload(string $key, UploadSource $source): UploadResult {
		$sftp = $this->connection();
		$final = $this->path(ObjectPaths::object($key));
		if ($sftp->stat($final) !== false) {
			throw new StoreException('Object ' . $key . ' already exists');
		}
		$temp = $this->path(ObjectPaths::temporary($key));
		$this->ensureDir(dirname($temp));

		$input = @fopen($source->path, 'rb');
		if ($input === false) {
			throw new StoreException('Cannot open ' . $source->path);
		}
		try {
			$reader = new HashingReader($input, $source->size, $source->throttle);
			// phpseclib stops on null; an empty string would loop forever.
			$ok = $sftp->put($temp, static function (int $length) use ($reader): ?string {
				$chunk = $reader->read($length);
				return $chunk === '' ? null : $chunk;
			}, SftpSession::SOURCE_CALLBACK);
			if (!$ok) {
				$this->assertConnected();
				throw new StoreException('Upload to ' . $temp . ' failed: ' . $this->lastError());
			}
			$sent = $reader->finish();
		} catch (\Throwable $e) {
			$this->removeQuietly($temp);
			throw $e;
		} finally {
			fclose($input);
		}

		try {
			$method = $this->verifyFile($temp, $source->size, $sent['sha256']);
			$this->ensureDir(dirname($final));
			if (!$sftp->rename($temp, $final)) {
				throw new StoreException('Cannot move uploaded object into place: ' . $this->lastError());
			}
		} catch (\Throwable $e) {
			$this->removeQuietly($temp);
			throw $e;
		}
		if ($source->metadata !== []) {
			try {
				$this->writeFile(ObjectPaths::meta($key), json_encode(
					$source->metadata + ['sha256' => $sent['sha256'], 'size' => $source->size],
					JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
				));
			} catch (\Throwable) {
				// Metadata only helps disaster recovery; the object is complete.
			}
		}
		return new UploadResult($source->size, $sent['sha256'], $sent['md5'], $method);
	}

	public function stat(string $key): ?ObjectStat {
		$sftp = $this->connection();
		$stat = $sftp->stat($this->path(ObjectPaths::object($key)));
		if ($stat === false) {
			$this->assertConnected();
			return null;
		}
		return new ObjectStat($key, (int)$stat['size']);
	}

	public function verify(string $key, int $size, string $sha256, string $md5, bool $deep): void {
		$stat = $this->stat($key);
		if ($stat === null) {
			throw new VerificationFailedException('Object ' . $key . ' is missing');
		}
		if ($stat->size !== $size) {
			throw new VerificationFailedException(sprintf('Object %s has %d bytes, expected %d', $key, $stat->size, $size));
		}
		if ($deep && $this->hashCommand() !== '') {
			$actual = $this->remoteHash($this->path(ObjectPaths::object($key)), $size);
			if (!hash_equals($sha256, $actual)) {
				throw new VerificationFailedException('Object ' . $key . ' has a different SHA-256 on the server');
			}
		}
	}

	public function rangeReader(string $key): RangeReader {
		$path = $this->path(ObjectPaths::object($key));
		return new class($this, $path) implements RangeReader {
			public function __construct(
				private readonly SftpStore $store,
				private readonly string $path,
			) {
			}

			public function openAt(int $offset) {
				return $this->store->openStream($this->path, $offset);
			}
		};
	}

	/**
	 * @internal used by the range reader
	 * @return resource
	 */
	public function openStream(string $absolutePath, int $offset) {
		try {
			return SftpObjectStream::open($this->connection(), $absolutePath, $offset);
		} catch (\RuntimeException $e) {
			$this->assertConnected();
			throw new StoreException($e->getMessage(), 0, $e);
		}
	}

	public function moveToTrash(string $key, string $day): void {
		$sftp = $this->connection();
		$to = $this->path(ObjectPaths::trashed($key, $day));
		$this->ensureDir(dirname($to));
		if (!$sftp->rename($this->path(ObjectPaths::object($key)), $to)) {
			throw new StoreException('Cannot move ' . $key . ' to trash: ' . $this->lastError());
		}
		$sftp->rename($this->path(ObjectPaths::meta($key)), $to . '.meta.json');
	}

	public function restoreFromTrash(string $key, string $day): void {
		$sftp = $this->connection();
		$from = $this->path(ObjectPaths::trashed($key, $day));
		$to = $this->path(ObjectPaths::object($key));
		$this->ensureDir(dirname($to));
		if (!$sftp->rename($from, $to)) {
			throw new StoreException('Cannot restore ' . $key . ' from trash: ' . $this->lastError());
		}
		$sftp->rename($from . '.meta.json', $this->path(ObjectPaths::meta($key)));
	}

	public function purgeTrashed(string $key, string $day): void {
		$sftp = $this->connection();
		$path = $this->path(ObjectPaths::trashed($key, $day));
		if ($sftp->stat($path) !== false && !$sftp->delete($path, false)) {
			throw new StoreException('Cannot purge ' . $key . ': ' . $this->lastError());
		}
		$sftp->delete($path . '.meta.json', false);
	}

	public function deleteUnreferenced(string $key): void {
		$sftp = $this->connection();
		$path = $this->path(ObjectPaths::object($key));
		if ($sftp->stat($path) !== false && !$sftp->delete($path, false)) {
			throw new StoreException('Cannot delete ' . $key . ': ' . $this->lastError());
		}
		$sftp->delete($this->path(ObjectPaths::meta($key)), false);
	}

	public function iterateObjects(): \Generator {
		$sftp = $this->connection();
		$base = $this->path(ObjectPaths::OBJECTS);
		foreach ($this->listNames($base) as $first) {
			if (preg_match('/^[0-9a-f]{2}$/', $first) !== 1) {
				continue;
			}
			foreach ($this->listNames($base . '/' . $first) as $second) {
				if (preg_match('/^[0-9a-f]{2}$/', $second) !== 1) {
					continue;
				}
				$entries = $sftp->rawlist($base . '/' . $first . '/' . $second);
				if ($entries === false) {
					throw new StoreException('Cannot list ' . $first . '/' . $second . ': ' . $this->lastError());
				}
				foreach ($entries as $name => $attributes) {
					if (preg_match('/^[0-9a-f]{32}$/', (string)$name) === 1) {
						yield new ObjectStat((string)$name, (int)($attributes['size'] ?? -1));
					}
				}
			}
		}
	}

	public function cleanupTemporary(int $olderThanSeconds): int {
		$sftp = $this->connection();
		$dir = $this->path(ObjectPaths::TMP);
		$entries = $sftp->rawlist($dir);
		if ($entries === false) {
			return 0;
		}
		$removed = 0;
		$cutoff = time() - $olderThanSeconds;
		foreach ($entries as $name => $attributes) {
			$name = (string)$name;
			if (str_ends_with($name, '.upload') && (int)($attributes['mtime'] ?? PHP_INT_MAX) < $cutoff && $sftp->delete($dir . '/' . $name, false)) {
				$removed++;
			}
		}
		return $removed;
	}

	private function connection(): SftpSession {
		if ($this->sftp !== null && $this->sftp->isConnected()) {
			return $this->sftp;
		}
		$this->drop();
		$sftp = SftpSession::create($this->host, $this->port, $this->timeout);
		$sftp->setTimeout($this->timeout);
		$hostKey = $sftp->getServerPublicHostKey();
		if (!is_string($hostKey)) {
			throw new StoreUnavailableException(self::cannotConnect($this->host, $this->port, $sftp->failure()));
		}
		$fingerprint = self::fingerprint($hostKey);
		if ($this->hostKeyFingerprint === '') {
			throw new StoreException('The SFTP host key has not been confirmed yet. Its fingerprint is ' . $fingerprint);
		}
		if (!hash_equals($this->hostKeyFingerprint, $fingerprint)) {
			// Never send credentials to a server we cannot identify.
			throw new StoreException(sprintf('SFTP host key mismatch: expected %s, got %s. Possible man-in-the-middle attack; refusing to log in.', $this->hostKeyFingerprint, $fingerprint));
		}
		if ($this->privateKey !== '') {
			$credential = SftpSession::privateKey($this->privateKey);
			if ($credential === null) {
				throw new StoreException('The configured private key cannot be loaded (RSA keys in PEM format are supported)');
			}
		} else {
			$credential = $this->password;
		}
		if (!$sftp->login($this->user, $credential)) {
			if (!$sftp->isConnected()) {
				throw new StoreUnavailableException(sprintf('Connection to %s:%d lost while logging in', $this->host, $this->port));
			}
			// The server is there and said no: a configuration problem, not an
			// offline NAS, so the offline circuit breaker must not trip.
			throw new StoreException('SFTP login refused for user ' . $this->user . ': check the password or that the public key is in authorized_keys');
		}
		$sftp->disableStatCache();
		$this->sftp = $sftp;
		return $sftp;
	}

	private function drop(): void {
		if ($this->sftp !== null) {
			@$this->sftp->disconnect();
		}
		$this->sftp = null;
		$this->hashCommand = null;
		$this->knownDirs = [];
	}

	private function rootPath(): string {
		if ($this->rootPath === null) {
			$sftp = $this->connection();
			$root = trim($this->root);
			if ($root === '' || $root[0] !== '/') {
				$home = $sftp->pwd();
				if (!is_string($home)) {
					throw new StoreUnavailableException('Cannot determine the SFTP home directory');
				}
				$root = rtrim($home, '/') . ($root === '' ? '' : '/' . $root);
			}
			$this->rootPath = rtrim($root, '/');
		}
		return $this->rootPath;
	}

	private function path(string $relative): string {
		return $this->rootPath() . '/' . $relative;
	}

	private function ensureDir(string $dir): void {
		if (isset($this->knownDirs[$dir])) {
			return;
		}
		$sftp = $this->connection();
		// Only the NAS user may look in: the objects are users' files, and the
		// manifest and the metadata name them.
		if (!$sftp->isDir($dir) && !$sftp->mkdir($dir, 0700, true) && !$sftp->isDir($dir)) {
			$this->assertConnected();
			throw new StoreException('Cannot create directory ' . $dir . ': ' . $this->lastError());
		}
		$this->knownDirs[$dir] = true;
	}

	/**
	 * Verify a just-uploaded file and say how it was verified.
	 *
	 * @throws VerificationFailedException
	 */
	private function verifyFile(string $path, int $size, string $sha256): string {
		$stat = $this->connection()->stat($path);
		if ($stat === false || (int)$stat['size'] !== $size) {
			throw new VerificationFailedException('Uploaded file has the wrong size on the server');
		}
		if ($this->hashCommand() !== '') {
			if (!hash_equals($sha256, $this->remoteHash($path, $size))) {
				throw new VerificationFailedException('Uploaded file has a different SHA-256 on the server');
			}
			return 'sha256-remote';
		}
		if ($this->verifyMode === 'remote-hash') {
			throw new VerificationFailedException('Remote hashing was required but is not available on this server');
		}
		$stream = $this->openStream($path, 0);
		try {
			$hashes = HashingReader::hashStream($stream);
		} finally {
			fclose($stream);
		}
		if ($hashes['size'] !== $size || !hash_equals($sha256, $hashes['sha256'])) {
			throw new VerificationFailedException('Read-back of the uploaded file does not match');
		}
		return 'sha256-readback';
	}

	/**
	 * Detect a usable hash command once per connection. A command only counts
	 * as usable if it hashes a probe file correctly, which also proves that
	 * shell and SFTP see the same paths.
	 */
	private function hashCommand(): string {
		if ($this->hashCommand !== null) {
			return $this->hashCommand;
		}
		$this->hashCommand = '';
		if ($this->verifyMode === 'read-back') {
			return '';
		}
		$sftp = $this->connection();
		$probe = $this->path(ObjectPaths::TMP) . '/hash-probe-' . bin2hex(random_bytes(6));
		$content = random_bytes(4096);
		try {
			$this->ensureDir(dirname($probe));
		} catch (StoreException) {
			return '';
		}
		if (!$sftp->put($probe, $content)) {
			return '';
		}
		$expected = hash('sha256', $content);
		try {
			foreach (['sha256sum --', 'sha256 -q', 'shasum -a 256'] as $command) {
				$output = @$sftp->exec($command . ' ' . escapeshellarg($probe) . ' 2>/dev/null');
				if (is_string($output) && preg_match('/^([0-9a-f]{64})\b/', trim($output), $m) === 1 && $m[1] === $expected) {
					$this->hashCommand = $command;
					break;
				}
			}
		} finally {
			$sftp->delete($probe, false);
		}
		return $this->hashCommand;
	}

	/**
	 * @throws StoreException if no hash comes back (a NAS too slow for the
	 *  time allowed, a file it cannot read just now). That says nothing about
	 *  the content, so it is no VerificationFailedException: a caller tries
	 *  again later instead of taking the object for damaged.
	 */
	private function remoteHash(string $path, int $size): string {
		$command = $this->hashCommand();
		$sftp = $this->connection();
		$sftp->setTimeout($this->timeout + intdiv($size, self::SLOWEST_HASH_RATE));
		try {
			$output = $sftp->exec($command . ' ' . escapeshellarg($path) . ' 2>/dev/null');
		} finally {
			$sftp->setTimeout($this->timeout);
		}
		if (!is_string($output) || preg_match('/^([0-9a-f]{64})\b/', trim($output), $m) !== 1) {
			$this->assertConnected();
			// A hash that still comes must not be taken for the next answer.
			$this->drop();
			throw new StoreException('The SFTP server did not hash ' . basename($path) . ' (too slow, or it cannot read the file)');
		}
		return $m[1];
	}

	/**
	 * @return list<string>
	 */
	private function listNames(string $dir): array {
		$names = $this->connection()->nlist($dir);
		if ($names === false) {
			$this->assertConnected();
			return [];
		}
		return array_values(array_filter(array_map('strval', $names), static fn (string $e): bool => $e !== '.' && $e !== '..'));
	}

	private function removeQuietly(string $path): void {
		try {
			$this->connection()->delete($path, false);
		} catch (\Throwable) {
			// Housekeeping removes leftovers in tmp/ later.
		}
	}

	private function assertConnected(): void {
		if ($this->sftp === null || !$this->sftp->isConnected()) {
			$this->drop();
			throw new StoreUnavailableException('Lost the connection to the SFTP server');
		}
	}

	private function lastError(): string {
		$error = $this->sftp?->getLastSFTPError();
		return is_string($error) && $error !== '' ? $error : 'unknown error';
	}
}

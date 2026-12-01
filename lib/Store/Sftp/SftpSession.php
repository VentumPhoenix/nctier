<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store\Sftp;

/**
 * One SFTP connection through the phpseclib that Nextcloud ships: version 2
 * (namespace phpseclib, up to Nextcloud 31) or version 3 (namespace
 * phpseclib3, later releases).
 *
 * Version 3 throws where version 2 returned false and closed the connection:
 * on a timeout, a dropped connection or a protocol error. SftpStore relies
 * on the behaviour of version 2, so this class gives it for both: false, and
 * a closed connection that SftpStore then reports as an offline NAS.
 */
final class SftpSession {
	/** SFTP::SOURCE_CALLBACK, the same in both versions. */
	public const SOURCE_CALLBACK = 16;

	private ?\Throwable $lastFailure = null;
	/** Whether phpseclib has started the SFTP subsystem (see sendPacket()) */
	private bool $started = false;

	private function __construct(
		private readonly object $sftp,
		private readonly bool $version3,
	) {
	}

	public static function create(string $host, int $port, int $timeout): self {
		if (class_exists(\phpseclib3\Net\SFTP::class)) {
			return new self(new \phpseclib3\Net\SFTP($host, $port, $timeout), true);
		}
		return new self(new \phpseclib\Net\SFTP($host, $port, $timeout), false);
	}

	/**
	 * A private key in PEM format, ready for login(), or null if it cannot be
	 * read.
	 */
	public static function privateKey(string $pem): ?object {
		if (class_exists(\phpseclib3\Crypt\PublicKeyLoader::class)) {
			try {
				$key = \phpseclib3\Crypt\PublicKeyLoader::load($pem);
			} catch (\Throwable) {
				return null;
			}
			return $key instanceof \phpseclib3\Crypt\Common\PrivateKey ? $key : null;
		}
		$rsa = new \phpseclib\Crypt\RSA();
		return $rsa->loadKey($pem) ? $rsa : null;
	}

	public function getServerPublicHostKey(): string|false {
		$key = $this->guard(fn () => @$this->sftp->getServerPublicHostKey());
		return is_string($key) ? $key : false;
	}

	public function login(string $user, string|object $credential): bool {
		return $this->guard(fn () => @$this->sftp->login($user, $credential)) === true;
	}

	public function isConnected(): bool {
		return (bool)$this->sftp->isConnected();
	}

	public function setTimeout(int $timeout): void {
		$this->sftp->setTimeout($timeout);
	}

	public function disableStatCache(): void {
		$this->sftp->disableStatCache();
	}

	public function disconnect(): void {
		try {
			@$this->sftp->disconnect();
		} catch (\Throwable) {
			// Already gone.
		}
	}

	public function pwd(): string|false {
		$path = $this->guard(fn () => $this->sftp->pwd());
		return is_string($path) ? $path : false;
	}

	/**
	 * @return array<string, mixed>|false
	 */
	public function stat(string $path): array|false {
		$stat = $this->guard(fn () => $this->sftp->stat($path));
		return is_array($stat) ? $stat : false;
	}

	public function get(string $path): string|false {
		$data = $this->guard(fn () => $this->sftp->get($path));
		return is_string($data) ? $data : false;
	}

	/**
	 * @param string|\Closure(int): ?string $data the content, or with
	 *     SOURCE_CALLBACK a function that returns the next chunk, null at the end
	 */
	public function put(string $remote, string|\Closure $data, ?int $mode = null): bool {
		if (!$data instanceof \Closure) {
			return $this->guard(fn () => $this->sftp->put($remote, $data)) === true;
		}
		// An exception of the caller's own function is its own, not a
		// connection problem: end the upload, then throw it.
		$failure = null;
		$source = static function (int $length) use ($data, &$failure): ?string {
			try {
				return $data($length);
			} catch (\Throwable $e) {
				$failure = $e;
				return null;
			}
		};
		$ok = $this->guard(fn () => $this->sftp->put($remote, $source, $mode ?? self::SOURCE_CALLBACK)) === true;
		if ($failure !== null) {
			throw $failure;
		}
		return $ok;
	}

	public function delete(string $path, bool $recursive = true): bool {
		return $this->guard(fn () => $this->sftp->delete($path, $recursive)) === true;
	}

	public function rename(string $from, string $to): bool {
		return $this->guard(fn () => $this->sftp->rename($from, $to)) === true;
	}

	/**
	 * @return list<string>|false
	 */
	public function nlist(string $dir): array|false {
		$names = $this->guard(fn () => $this->sftp->nlist($dir));
		return is_array($names) ? array_values(array_map('strval', $names)) : false;
	}

	/**
	 * @return array<string, array<string, mixed>>|false
	 */
	public function rawlist(string $dir): array|false {
		$entries = $this->guard(fn () => $this->sftp->rawlist($dir));
		return is_array($entries) ? $entries : false;
	}

	public function isDir(string $path): bool {
		return $this->guard(fn () => $this->sftp->is_dir($path)) === true;
	}

	public function mkdir(string $dir, int $mode = -1, bool $recursive = false): bool {
		return $this->guard(fn () => $this->sftp->mkdir($dir, $mode, $recursive)) === true;
	}

	public function exec(string $command): string|false {
		$output = $this->guard(fn () => @$this->sftp->exec($command));
		return is_string($output) ? $output : false;
	}

	/**
	 * Why the last call failed, if phpseclib said so (version 3 only).
	 */
	public function failure(): string {
		return $this->lastFailure?->getMessage() ?? '';
	}

	public function getLastSFTPError(): string {
		$error = $this->sftp->getLastSFTPError();
		if (is_string($error) && $error !== '') {
			return $error;
		}
		return $this->lastFailure?->getMessage() ?? '';
	}

	/*
	 * Streaming reads (SftpObjectStream) send SSH_FXP packets themselves, as
	 * Nextcloud's own SFTPReadStream does. The packet methods are public in
	 * version 2 and private in version 3.
	 */

	/**
	 * @param int $requestId tells the answers of requests in flight at once apart
	 */
	public function sendPacket(int $type, string $data, int $requestId = 1): bool {
		// phpseclib starts the SFTP subsystem with the first of its own calls.
		// A packet sent past it before then finds no SFTP channel, and is
		// never answered: after a reconnect, a read can come first.
		if (!$this->started) {
			if ($this->pwd() === false) {
				return false;
			}
			$this->started = true;
		}
		return $this->guard(function () use ($type, $data, $requestId) {
			if (!$this->version3) {
				return $this->sftp->_send_sftp_packet($type, $data, $requestId);
			}
			$this->invoke('send_sftp_packet', [$type, $data, $requestId]);
			return true;
		}) === true;
	}

	/**
	 * @param ?int $requestId the answer to that request; null for the next one
	 */
	public function receivePacket(?int $requestId = null): string|false {
		$packet = $this->guard(fn () => $this->version3 ? $this->invoke('get_sftp_packet', [$requestId]) : $this->sftp->_get_sftp_packet($requestId));
		return is_string($packet) ? $packet : false;
	}

	public function packetType(): int {
		if (!$this->version3) {
			return (int)$this->sftp->packet_type;
		}
		return (int)(new \ReflectionProperty($this->sftp, 'packet_type'))->getValue($this->sftp);
	}

	public function closeHandle(string $handle): void {
		$this->guard(fn () => $this->version3 ? $this->invoke('close_handle', [$handle]) : $this->sftp->_close_handle($handle));
	}

	/**
	 * @param list<mixed> $arguments
	 */
	private function invoke(string $method, array $arguments): mixed {
		return (new \ReflectionMethod($this->sftp, $method))->invokeArgs($this->sftp, $arguments);
	}

	/**
	 * Version 3 throws runtime exceptions for timeouts, dropped connections
	 * and protocol errors; the connection is then in an unknown state.
	 */
	private function guard(\Closure $call): mixed {
		try {
			return $call();
		} catch (\RuntimeException $e) {
			$this->lastFailure = $e;
			$this->disconnect();
			return false;
		}
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Stream;

/**
 * Read-only, seekable PHP stream over a remote object.
 *
 * Seeks are lazy: the upstream connection is (re)opened at the new offset on
 * the next read, so HTTP range requests only transfer what they need.
 *
 * When the object is read sequentially from offset 0 to its end without any
 * seek, the stream hashes everything and returns the final chunk only if the
 * SHA-256 matches. A corrupted object therefore never reaches a consumer in
 * full: the read fails just before the end (see docs/design.md, section 5.5).
 *
 * @psalm-suppress PropertyNotSetInConstructor stream wrapper instances are created by PHP
 */
final class ObjectReadStream {
	public const PROTOCOL = 'nctierobj';
	private const STALL_TIMEOUT = 120.0;

	/** @var resource|null set by PHP */
	public $context;

	private RangeReader $reader;
	private int $size;
	private string $sha256;
	/** @var null|\Closure(string, ?\Throwable): void */
	private ?\Closure $onError = null;
	/** @var null|\Closure(): void */
	private ?\Closure $onVerified = null;

	private int $position = 0;
	/** @var resource|null */
	private $upstream = null;
	private int $upstreamPosition = 0;
	private ?\HashContext $hash = null;
	private bool $failed = false;

	/**
	 * @param null|callable(string, ?\Throwable): void $onError called once when the stream fails
	 * @param null|callable(): void $onVerified called after a complete, verified sequential read
	 * @return resource
	 */
	public static function open(RangeReader $reader, int $size, string $sha256, ?callable $onError = null, ?callable $onVerified = null) {
		self::register();
		$context = stream_context_create([
			self::PROTOCOL => [
				'reader' => $reader,
				'size' => $size,
				'sha256' => $sha256,
				'onError' => $onError === null ? null : \Closure::fromCallable($onError),
				'onVerified' => $onVerified === null ? null : \Closure::fromCallable($onVerified),
			],
		]);
		$handle = fopen(self::PROTOCOL . '://object', 'rb', false, $context);
		if ($handle === false) {
			throw new \RuntimeException('Cannot open remote object stream');
		}
		return $handle;
	}

	public static function register(): void {
		if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
			stream_wrapper_register(self::PROTOCOL, self::class);
		}
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		if ($mode !== 'r' && $mode !== 'rb') {
			return false;
		}
		$contextOptions = stream_context_get_options($this->context)[self::PROTOCOL] ?? null;
		if (!is_array($contextOptions) || !($contextOptions['reader'] ?? null) instanceof RangeReader) {
			return false;
		}
		$this->reader = $contextOptions['reader'];
		$this->size = (int)$contextOptions['size'];
		$this->sha256 = (string)$contextOptions['sha256'];
		$this->onError = $contextOptions['onError'] ?? null;
		$this->onVerified = $contextOptions['onVerified'] ?? null;
		$this->hash = hash_init('sha256');
		return true;
	}

	public function stream_read(int $count): string|false {
		if ($this->failed) {
			return false;
		}
		if ($this->position >= $this->size || $count <= 0) {
			return '';
		}
		$want = min($count, $this->size - $this->position);
		try {
			$data = $this->readUpstream($want);
		} catch (\Throwable $e) {
			$this->fail('Reading from the remote store failed: ' . $e->getMessage(), $e);
			return false;
		}
		if ($data === '') {
			$this->fail(sprintf('Remote object ended after %d of %d bytes', $this->position, $this->size));
			return false;
		}

		if ($this->hash !== null) {
			hash_update($this->hash, $data);
			if ($this->position + strlen($data) === $this->size) {
				$actual = hash_final($this->hash);
				$this->hash = null;
				if (!hash_equals($this->sha256, $actual)) {
					$message = 'Remote object failed SHA-256 verification';
					$this->fail($message, new ContentMismatchException($message));
					return false;
				}
				if ($this->onVerified !== null) {
					($this->onVerified)();
				}
			}
		}

		$this->position += strlen($data);
		return $data;
	}

	public function stream_seek(int $offset, int $whence = SEEK_SET): bool {
		$target = match ($whence) {
			SEEK_SET => $offset,
			SEEK_CUR => $this->position + $offset,
			SEEK_END => $this->size + $offset,
			default => -1,
		};
		if ($target < 0 || $target > $this->size) {
			return false;
		}
		if ($target !== $this->position) {
			// Partial or out-of-order reads cannot be verified as a whole.
			$this->hash = null;
			$this->position = $target;
		}
		return true;
	}

	public function stream_tell(): int {
		return $this->position;
	}

	public function stream_eof(): bool {
		return $this->failed || $this->position >= $this->size;
	}

	/**
	 * @return array<string, int>
	 */
	public function stream_stat(): array {
		return ['size' => $this->size, 'mode' => 0100444];
	}

	public function stream_close(): void {
		$this->closeUpstream();
	}

	public function stream_set_option(int $option, int $arg1, ?int $arg2): bool {
		return false;
	}

	private function readUpstream(int $want): string {
		if ($this->upstream === null || $this->upstreamPosition !== $this->position) {
			$this->closeUpstream();
			$this->upstream = $this->reader->openAt($this->position);
			$this->upstreamPosition = $this->position;
		}
		$data = '';
		$deadline = null;
		while ($data === '') {
			$chunk = fread($this->upstream, $want);
			if ($chunk === false) {
				throw new \RuntimeException('Read error on remote stream');
			}
			if ($chunk === '') {
				if (feof($this->upstream)) {
					break;
				}
				// A blocking stream returned nothing without EOF; do not spin.
				$deadline ??= microtime(true) + self::STALL_TIMEOUT;
				if (microtime(true) > $deadline) {
					throw new \RuntimeException('Remote stream stalled');
				}
				usleep(10000);
				continue;
			}
			$data = $chunk;
		}
		$this->upstreamPosition += strlen($data);
		return $data;
	}

	private function closeUpstream(): void {
		if (is_resource($this->upstream)) {
			fclose($this->upstream);
		}
		$this->upstream = null;
	}

	private function fail(string $message, ?\Throwable $previous = null): void {
		$this->failed = true;
		$this->closeUpstream();
		if ($this->onError !== null) {
			$callback = $this->onError;
			$this->onError = null;
			$callback($message, $previous);
		}
	}
}

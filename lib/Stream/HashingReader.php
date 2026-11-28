<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Stream;

/**
 * Reads a local file for upload while hashing exactly the bytes handed out.
 *
 * The hashes therefore describe what was sent, not what the file contains
 * at some other moment. finish() fails if the file turned out shorter or
 * longer than expected.
 */
final class HashingReader {
	private \HashContext $sha256;
	private \HashContext $md5;
	private int $bytesRead = 0;
	private bool $finished = false;

	/**
	 * @param resource $handle positioned at offset 0
	 */
	public function __construct(
		private $handle,
		private readonly int $expectedSize,
		private readonly ?Throttle $throttle = null,
	) {
		$this->sha256 = hash_init('sha256');
		$this->md5 = hash_init('md5');
	}

	/**
	 * @return string up to $length bytes; '' once the expected size has been read
	 */
	public function read(int $length): string {
		if ($this->finished) {
			throw new \LogicException('Reader already finished');
		}
		$remaining = $this->expectedSize - $this->bytesRead;
		if ($remaining <= 0) {
			// Detect files that grew while being uploaded.
			$extra = fread($this->handle, 1);
			if ($extra !== false && $extra !== '') {
				throw new SourceChangedException('File is larger than expected');
			}
			return '';
		}
		$chunk = fread($this->handle, min($length, $remaining));
		if ($chunk === false) {
			throw new \RuntimeException('Read error on local file');
		}
		if ($chunk === '') {
			throw new SourceChangedException(sprintf('File ended after %d of %d bytes', $this->bytesRead, $this->expectedSize));
		}
		hash_update($this->sha256, $chunk);
		hash_update($this->md5, $chunk);
		$this->bytesRead += strlen($chunk);
		$this->throttle?->consume(strlen($chunk));
		return $chunk;
	}

	public function bytesRead(): int {
		return $this->bytesRead;
	}

	/**
	 * Copy everything into $target, which may be any writable stream.
	 *
	 * @param resource $target
	 */
	public function copyTo($target, int $chunkSize = 1048576): void {
		while (($chunk = $this->read($chunkSize)) !== '') {
			$offset = 0;
			$length = strlen($chunk);
			while ($offset < $length) {
				$written = fwrite($target, substr($chunk, $offset));
				if ($written === false || $written === 0) {
					throw new \RuntimeException('Write error while copying');
				}
				$offset += $written;
			}
		}
	}

	/**
	 * @return array{sha256: string, md5: string, size: int}
	 */
	public function finish(): array {
		if ($this->bytesRead !== $this->expectedSize) {
			throw new SourceChangedException(sprintf('Read %d of %d bytes', $this->bytesRead, $this->expectedSize));
		}
		// One more read attempt catches a file that grew after the last chunk.
		$this->read(1);
		$this->finished = true;
		return [
			'sha256' => hash_final($this->sha256),
			'md5' => hash_final($this->md5),
			'size' => $this->bytesRead,
		];
	}

	/**
	 * Hash a whole stream from its current position.
	 *
	 * @param resource $handle
	 * @return array{sha256: string, md5: string, size: int}
	 */
	public static function hashStream($handle, ?Throttle $throttle = null): array {
		$sha256 = hash_init('sha256');
		$md5 = hash_init('md5');
		$size = 0;
		while (!feof($handle)) {
			$chunk = fread($handle, 1048576);
			if ($chunk === false) {
				throw new \RuntimeException('Read error while hashing');
			}
			if ($chunk === '') {
				continue;
			}
			hash_update($sha256, $chunk);
			hash_update($md5, $chunk);
			$size += strlen($chunk);
			$throttle?->consume(strlen($chunk));
		}
		return ['sha256' => hash_final($sha256), 'md5' => hash_final($md5), 'size' => $size];
	}
}

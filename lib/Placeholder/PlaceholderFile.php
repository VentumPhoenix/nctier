<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Placeholder;

/**
 * Operations on placeholder files at the physical (file system) level.
 *
 * Nothing in here replaces an existing file: placeholders are always built as
 * a temporary file next to their target. Moving them into place, with the
 * locking and re-checks that requires, is the job of the services.
 */
final class PlaceholderFile {
	private const TEMP_PATTERN = '/^\..*\.nctier-[0-9a-f]{12}\.part$/s';
	private const RESTORE_PATTERN = '/^\..*\.nctier-restore-[0-9a-f]{12}\.part$/s';

	public function __construct(
		private readonly PlaceholderFormat $format,
	) {
	}

	public function format(): PlaceholderFormat {
		return $this->format;
	}

	/**
	 * Inspect an open, seekable handle. The handle's position is undefined
	 * afterwards.
	 *
	 * @param resource $handle
	 * @return Placeholder|null null if the file is not a placeholder
	 * @throws InvalidPlaceholderException if it is a damaged placeholder
	 */
	public function readFromHandle($handle, int $fileSize): ?Placeholder {
		if ($fileSize < PlaceholderFormat::MIN_FILE_SIZE) {
			return null;
		}
		if (fseek($handle, 0) !== 0) {
			throw new \RuntimeException('Cannot seek to the start of the file');
		}
		$magic = self::readExactly($handle, PlaceholderFormat::magicLength());
		if ($magic === null || !PlaceholderFormat::hasMagic($magic)) {
			return null;
		}
		$rest = self::readExactly($handle, PlaceholderFormat::HEADER_SIZE - strlen($magic));
		if ($rest === null) {
			throw new InvalidPlaceholderException('Placeholder header is truncated');
		}
		$placeholder = $this->format->decode($magic . $rest);
		if ($placeholder->size !== $fileSize) {
			throw new InvalidPlaceholderException(sprintf(
				'Placeholder records size %d but the file has %d bytes',
				$placeholder->size,
				$fileSize,
			));
		}
		return $placeholder;
	}

	/**
	 * @return Placeholder|null null if the path is not a regular file or not a placeholder
	 * @throws InvalidPlaceholderException if it is a damaged placeholder
	 */
	public function readFromPath(string $path): ?Placeholder {
		clearstatcache(true, $path);
		if (is_link($path) || !is_file($path)) {
			return null;
		}
		$size = filesize($path);
		if ($size === false || $size < PlaceholderFormat::MIN_FILE_SIZE) {
			return null;
		}
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			throw new \RuntimeException('Cannot open ' . $path . ' for reading');
		}
		try {
			return $this->readFromHandle($handle, $size);
		} finally {
			fclose($handle);
		}
	}

	/**
	 * Create a complete, verified placeholder as a temporary file in the
	 * directory of $targetPath. The caller moves it into place.
	 *
	 * @return string path of the temporary file
	 */
	public function createTemp(string $targetPath, Placeholder $placeholder, int $mtime, int $permissions): string {
		$temp = self::tempPathFor($targetPath);
		$handle = @fopen($temp, 'xb');
		if ($handle === false) {
			throw new \RuntimeException('Cannot create temporary placeholder ' . $temp);
		}
		try {
			$header = $this->format->encode($placeholder);
			if (fwrite($handle, $header) !== strlen($header)) {
				throw new \RuntimeException('Short write while creating placeholder');
			}
			if (!ftruncate($handle, $placeholder->size)) {
				throw new \RuntimeException('Cannot extend placeholder to its logical size');
			}
			if (!fflush($handle) || !fsync($handle)) {
				throw new \RuntimeException('Cannot flush placeholder to disk');
			}
		} catch (\Throwable $e) {
			fclose($handle);
			@unlink($temp);
			throw $e;
		}
		fclose($handle);

		try {
			if (!chmod($temp, $permissions & 0777)) {
				throw new \RuntimeException('Cannot set placeholder permissions');
			}
			if (!touch($temp, $mtime)) {
				throw new \RuntimeException('Cannot set placeholder mtime');
			}
			clearstatcache(true, $temp);
			$check = $this->readFromPath($temp);
			if ($check === null || !$check->sameObjectAs($placeholder)) {
				throw new \RuntimeException('Placeholder failed verification after writing');
			}
			if (filemtime($temp) !== $mtime) {
				throw new \RuntimeException('Placeholder mtime could not be preserved');
			}
		} catch (\Throwable $e) {
			@unlink($temp);
			throw $e;
		}
		return $temp;
	}

	/**
	 * A unique temporary name in the same directory. The ".part" suffix makes
	 * Nextcloud's scanner ignore it.
	 */
	public static function tempPathFor(string $targetPath): string {
		$base = basename($targetPath);
		if (strlen($base) > 180) {
			$base = substr($base, 0, 180);
		}
		return dirname($targetPath) . '/.' . $base . '.nctier-' . bin2hex(random_bytes(6)) . '.part';
	}

	/**
	 * Name for a file that preserves the content of a concurrent writer
	 * (FileSwap). Deliberately does not match isTempName(): housekeeping must
	 * never delete it, because it may be the only copy of that content.
	 */
	public static function restorePathFor(string $targetPath): string {
		$base = basename($targetPath);
		if (strlen($base) > 170) {
			$base = substr($base, 0, 170);
		}
		return dirname($targetPath) . '/.' . $base . '.nctier-restore-' . bin2hex(random_bytes(6)) . '.part';
	}

	public static function isTempName(string $name): bool {
		return preg_match(self::TEMP_PATTERN, $name) === 1;
	}

	/**
	 * Content saved from a write while a file was replaced (FileSwap), left
	 * where it is if it could not be moved back into place.
	 */
	public static function isRestoreName(string $name): bool {
		return preg_match(self::RESTORE_PATTERN, $name) === 1;
	}

	/**
	 * Bytes actually allocated on disk, or null if unknown.
	 */
	public static function allocatedBytes(string $path): ?int {
		clearstatcache(true, $path);
		$stat = @stat($path);
		if ($stat === false || !isset($stat['blocks']) || $stat['blocks'] < 0) {
			return null;
		}
		return $stat['blocks'] * 512;
	}

	/**
	 * @param resource $handle
	 * @return string|null null if the stream ended before $length bytes
	 */
	public static function readExactly($handle, int $length): ?string {
		$data = '';
		while (strlen($data) < $length) {
			$chunk = fread($handle, $length - strlen($data));
			if ($chunk === false || $chunk === '') {
				return null;
			}
			$data .= $chunk;
		}
		return $data;
	}
}

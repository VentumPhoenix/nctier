<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Placeholder\PlaceholderFile;

/**
 * Atomic replacement of a local file, with a safety net against writers that
 * bypass Nextcloud's locking (design §7.2, step 6).
 */
final class FileSwap {
	/**
	 * @return array{ino: int, size: int, mtime: int, ctime: int, mode: int, nlink: int}|null
	 *         null unless $path is a regular file (symlinks are not followed)
	 */
	public static function lstat(string $path): ?array {
		clearstatcache(true, $path);
		$stat = @lstat($path);
		if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
			return null;
		}
		return self::normalize($stat);
	}

	/**
	 * @param array{ino: int, size: int, mtime: int, ctime: int} $a
	 * @param array{ino: int, size: int, mtime: int, ctime: int} $b
	 */
	public static function sameFile(array $a, array $b): bool {
		return $a['ino'] === $b['ino'] && $a['size'] === $b['size'] && $a['mtime'] === $b['mtime'] && $a['ctime'] === $b['ctime'];
	}

	/**
	 * Move $temp over $target. Before that, $target must still be the file
	 * described by $expected; afterwards, the replaced file must not have
	 * been written to in the meantime. If it was, its content is put back and
	 * ConcurrentModificationException is thrown.
	 *
	 * @param array{ino: int, size: int, mtime: int, ctime: int, mode: int} $expected
	 * @param null|\Closure(): void $afterRename called right after the rename, for fault-injection tests
	 * @throws ConcurrentModificationException
	 */
	public static function replace(string $temp, string $target, array $expected, ?\Closure $afterRename = null): void {
		$handle = @fopen($target, 'rb');
		if ($handle === false) {
			throw new ConcurrentModificationException('Cannot open ' . $target . ' before replacing it');
		}
		try {
			$before = fstat($handle);
			if ($before === false || !self::sameFile(self::normalize($before), $expected)) {
				throw new ConcurrentModificationException('File changed before it could be replaced');
			}
			if (!@rename($temp, $target)) {
				throw new \RuntimeException('Cannot move ' . $temp . ' into place');
			}
			if ($afterRename !== null) {
				$afterRename();
			}
			// Size and mtime, not ctime: the rename itself gives the replaced
			// inode a new ctime, as its link count drops. A write sets the
			// mtime to now, and a file is only evicted with the mtime it had
			// when it was uploaded, at least a day old (min_age_days).
			$after = fstat($handle);
			if ($after === false || (int)$after['size'] !== (int)$before['size'] || (int)$after['mtime'] !== (int)$before['mtime']) {
				// Somebody wrote to the old file around the rename. Their data
				// lives in the inode we still hold open: put it back.
				self::restoreFromHandle($handle, $target, $after === false ? time() : (int)$after['mtime'], (int)$before['mode']);
				throw new ConcurrentModificationException('File was modified while being replaced; its new content was restored');
			}
		} finally {
			fclose($handle);
		}
	}

	/**
	 * @param resource $handle
	 */
	private static function restoreFromHandle($handle, string $target, int $mtime, int $mode): void {
		$restore = PlaceholderFile::restorePathFor($target);
		$out = @fopen($restore, 'xb');
		if ($out === false || fseek($handle, 0) !== 0) {
			throw new \RuntimeException('CRITICAL: cannot restore concurrently modified file ' . $target);
		}
		try {
			if (stream_copy_to_stream($handle, $out) === false || !fflush($out) || !fsync($out)) {
				throw new \RuntimeException('CRITICAL: cannot restore concurrently modified file ' . $target);
			}
		} finally {
			fclose($out);
		}
		@chmod($restore, $mode & 0777);
		@touch($restore, $mtime);
		if (!@rename($restore, $target)) {
			throw new \RuntimeException('CRITICAL: restored content of ' . $target . ' is at ' . $restore);
		}
	}

	/**
	 * @param array<int|string, int> $stat
	 * @return array{ino: int, size: int, mtime: int, ctime: int, mode: int, nlink: int}
	 */
	private static function normalize(array $stat): array {
		return [
			'ino' => (int)$stat['ino'],
			'size' => (int)$stat['size'],
			'mtime' => (int)$stat['mtime'],
			'ctime' => (int)$stat['ctime'],
			'mode' => (int)$stat['mode'],
			'nlink' => (int)$stat['nlink'],
		];
	}
}

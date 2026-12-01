<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store\Local;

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
 * Store in a directory of the server's file system, for example an NFS or SMB
 * mount of the NAS. Also the store used by the test suites.
 */
final class LocalDirStore implements RemoteStore {
	private readonly string $root;

	public function __construct(string $root) {
		if ($root === '' || $root[0] !== '/') {
			throw new \InvalidArgumentException('The store directory must be an absolute path');
		}
		$this->root = rtrim($root, '/');
	}

	public function type(): string {
		return 'local';
	}

	public function describe(): string {
		return 'local:' . $this->root;
	}

	public function root(): string {
		return $this->root;
	}

	public function ping(): void {
		clearstatcache(true, $this->root);
		if (!is_dir($this->root)) {
			throw new StoreUnavailableException('Store directory ' . $this->root . ' does not exist (is the NAS mounted?)');
		}
		if (!is_writable($this->root)) {
			throw new StoreUnavailableException('Store directory ' . $this->root . ' is not writable');
		}
	}

	public function capabilities(): StoreCapabilities {
		return new StoreCapabilities(true, 'SHA-256 re-read from the store directory');
	}

	public function readFile(string $relativePath): ?string {
		ObjectPaths::assertRelative($relativePath);
		$path = $this->path($relativePath);
		clearstatcache(true, $path);
		if (!is_file($path)) {
			return null;
		}
		$data = @file_get_contents($path);
		if ($data === false) {
			throw new StoreException('Cannot read ' . $relativePath);
		}
		return $data;
	}

	public function writeFile(string $relativePath, string $data): void {
		ObjectPaths::assertRelative($relativePath);
		$path = $this->path($relativePath);
		$this->ensureDir(dirname($path));
		$temp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
		$handle = @fopen($temp, 'xb');
		if ($handle === false) {
			throw new StoreException('Cannot create ' . $temp);
		}
		try {
			if (fwrite($handle, $data) !== strlen($data) || !fflush($handle) || !fsync($handle)) {
				throw new StoreException('Cannot write ' . $relativePath);
			}
		} finally {
			fclose($handle);
		}
		if (!@rename($temp, $path)) {
			@unlink($temp);
			throw new StoreException('Cannot replace ' . $relativePath);
		}
	}

	public function listRoot(): array {
		if (!is_dir($this->root)) {
			return [];
		}
		$entries = scandir($this->root);
		if ($entries === false) {
			throw new StoreException('Cannot list ' . $this->root);
		}
		return array_values(array_filter($entries, static fn (string $e): bool => $e !== '.' && $e !== '..'));
	}

	public function initializeLayout(): void {
		foreach ([ObjectPaths::OBJECTS, ObjectPaths::TMP, ObjectPaths::TRASH, ObjectPaths::MANIFESTS, ObjectPaths::INSTANCES] as $dir) {
			$this->ensureDir($this->path($dir));
		}
	}

	public function upload(string $key, UploadSource $source): UploadResult {
		$final = $this->path(ObjectPaths::object($key));
		if (file_exists($final)) {
			throw new StoreException('Object ' . $key . ' already exists');
		}
		$temp = $this->path(ObjectPaths::temporary($key));
		$this->ensureDir(dirname($temp));

		$input = @fopen($source->path, 'rb');
		if ($input === false) {
			throw new StoreException('Cannot open ' . $source->path);
		}
		$output = @fopen($temp, 'xb');
		if ($output === false) {
			fclose($input);
			throw new StoreUnavailableException('Cannot create ' . $temp);
		}
		try {
			$reader = new HashingReader($input, $source->size, $source->throttle);
			$reader->copyTo($output);
			$sent = $reader->finish();
			if (!fflush($output) || !fsync($output)) {
				throw new StoreException('Cannot flush ' . $temp);
			}
		} catch (\Throwable $e) {
			fclose($output);
			@unlink($temp);
			throw $e;
		} finally {
			fclose($input);
		}
		fclose($output);

		try {
			$this->hashFile($temp, $source->size, $sent['sha256']);
			$this->ensureDir(dirname($final));
			$this->publish($temp, $final);
		} catch (\Throwable $e) {
			@unlink($temp);
			throw $e;
		}
		if ($source->metadata !== []) {
			$this->writeFile(ObjectPaths::meta($key), json_encode(
				$source->metadata + ['sha256' => $sent['sha256'], 'size' => $source->size],
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
			));
		}
		return new UploadResult($source->size, $sent['sha256'], $sent['md5'], 'sha256-reread');
	}

	public function stat(string $key): ?ObjectStat {
		$path = $this->path(ObjectPaths::object($key));
		clearstatcache(true, $path);
		if (!is_file($path)) {
			if (!is_dir($this->root)) {
				throw new StoreUnavailableException('Store directory missing');
			}
			return null;
		}
		$size = filesize($path);
		if ($size === false) {
			throw new StoreException('Cannot stat ' . $key);
		}
		return new ObjectStat($key, $size);
	}

	public function verify(string $key, int $size, string $sha256, string $md5, bool $deep): void {
		$stat = $this->stat($key);
		if ($stat === null) {
			throw new VerificationFailedException('Object ' . $key . ' is missing');
		}
		if ($stat->size !== $size) {
			throw new VerificationFailedException(sprintf('Object %s has %d bytes, expected %d', $key, $stat->size, $size));
		}
		if ($deep) {
			$this->hashFile($this->path(ObjectPaths::object($key)), $size, $sha256);
		}
	}

	public function rangeReader(string $key): RangeReader {
		$path = $this->path(ObjectPaths::object($key));
		return new class($path) implements RangeReader {
			public function __construct(
				private readonly string $path,
			) {
			}

			public function openAt(int $offset) {
				$handle = @fopen($this->path, 'rb');
				if ($handle === false) {
					throw new StoreUnavailableException('Cannot open object ' . basename($this->path));
				}
				if ($offset > 0 && fseek($handle, $offset) !== 0) {
					fclose($handle);
					throw new StoreException('Cannot seek in object');
				}
				return $handle;
			}
		};
	}

	public function moveToTrash(string $key, string $day): void {
		$from = $this->path(ObjectPaths::object($key));
		$to = $this->path(ObjectPaths::trashed($key, $day));
		$this->ensureDir(dirname($to));
		if (!is_file($from)) {
			throw new StoreException('Object ' . $key . ' not found for trashing');
		}
		$this->publish($from, $to, true);
		$meta = $this->path(ObjectPaths::meta($key));
		if (is_file($meta)) {
			@rename($meta, $to . '.meta.json');
		}
	}

	public function restoreFromTrash(string $key, string $day): void {
		$from = $this->path(ObjectPaths::trashed($key, $day));
		$to = $this->path(ObjectPaths::object($key));
		if (!is_file($from)) {
			throw new StoreException('Trashed object ' . $key . ' not found');
		}
		$this->ensureDir(dirname($to));
		$this->publish($from, $to, true);
		if (is_file($from . '.meta.json')) {
			@rename($from . '.meta.json', $this->path(ObjectPaths::meta($key)));
		}
	}

	public function purgeTrashed(string $key, string $day): void {
		$path = $this->path(ObjectPaths::trashed($key, $day));
		if (is_file($path) && !@unlink($path)) {
			throw new StoreException('Cannot purge ' . $key);
		}
		@unlink($path . '.meta.json');
	}

	public function deleteUnreferenced(string $key): void {
		$path = $this->path(ObjectPaths::object($key));
		if (is_file($path) && !@unlink($path)) {
			throw new StoreException('Cannot delete ' . $key);
		}
		@unlink($this->path(ObjectPaths::meta($key)));
	}

	public function iterateObjects(): \Generator {
		$base = $this->path(ObjectPaths::OBJECTS);
		if (!is_dir($base)) {
			return;
		}
		foreach ($this->subdirectories($base) as $first) {
			foreach ($this->subdirectories($base . '/' . $first) as $second) {
				$dir = $base . '/' . $first . '/' . $second;
				$entries = scandir($dir);
				if ($entries === false) {
					throw new StoreException('Cannot list ' . $dir);
				}
				foreach ($entries as $entry) {
					if (preg_match('/^[0-9a-f]{32}$/', $entry) !== 1) {
						continue;
					}
					$size = filesize($dir . '/' . $entry);
					if ($size === false) {
						throw new StoreException('Cannot stat ' . $entry);
					}
					yield new ObjectStat($entry, $size);
				}
			}
		}
	}

	public function cleanupTemporary(int $olderThanSeconds): int {
		$dir = $this->path(ObjectPaths::TMP);
		if (!is_dir($dir)) {
			return 0;
		}
		$removed = 0;
		$cutoff = time() - $olderThanSeconds;
		foreach (scandir($dir) ?: [] as $entry) {
			if (!str_ends_with($entry, '.upload')) {
				continue;
			}
			$mtime = @filemtime($dir . '/' . $entry);
			if ($mtime !== false && $mtime < $cutoff && @unlink($dir . '/' . $entry)) {
				$removed++;
			}
		}
		return $removed;
	}

	private function path(string $relative): string {
		return $this->root . '/' . $relative;
	}

	private function ensureDir(string $dir): void {
		if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
			throw new StoreUnavailableException('Cannot create directory ' . $dir);
		}
	}

	/**
	 * Move $from to $to without ever replacing an existing file. Uses a hard
	 * link where the file system supports it, which fails atomically if the
	 * target exists.
	 */
	private function publish(string $from, string $to, bool $isMove = false): void {
		if (@link($from, $to)) {
			if (!@unlink($from)) {
				throw new StoreException('Cannot remove ' . $from . ' after linking');
			}
			return;
		}
		clearstatcache(true, $to);
		if (file_exists($to)) {
			throw new StoreException('Refusing to overwrite ' . $to);
		}
		if (!@rename($from, $to)) {
			throw new StoreException(($isMove ? 'Cannot move ' : 'Cannot publish ') . $from);
		}
	}

	/**
	 * @throws VerificationFailedException if the content differs
	 * @throws StoreException if it cannot be read (now): no proof of damage
	 */
	private function hashFile(string $path, int $size, string $sha256): void {
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			throw new StoreException('Cannot read ' . $path);
		}
		try {
			$actual = HashingReader::hashStream($handle);
		} catch (\RuntimeException $e) {
			throw new StoreException('Could not read ' . $path . ': ' . $e->getMessage(), 0, $e);
		} finally {
			fclose($handle);
		}
		// Its size was right a moment ago: a shorter read is a read error.
		if ($actual['size'] < $size) {
			throw new StoreException('Could not read all of ' . $path);
		}
		if ($actual['size'] !== $size || !hash_equals($sha256, $actual['sha256'])) {
			throw new VerificationFailedException('Stored object does not match the uploaded data');
		}
	}

	/**
	 * @return list<string>
	 */
	private function subdirectories(string $dir): array {
		$entries = scandir($dir);
		if ($entries === false) {
			throw new StoreException('Cannot list ' . $dir);
		}
		return array_values(array_filter($entries, static fn (string $e): bool => preg_match('/^[0-9a-f]{2}$/', $e) === 1 && is_dir($dir . '/' . $e)));
	}
}

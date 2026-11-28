<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit;

trait TempDirTrait {
	private ?string $tempDir = null;

	protected function tempDir(): string {
		if ($this->tempDir === null) {
			$dir = sys_get_temp_dir() . '/nctier-test-' . bin2hex(random_bytes(6));
			if (!mkdir($dir, 0700, true)) {
				throw new \RuntimeException('Cannot create ' . $dir);
			}
			$this->tempDir = $dir;
		}
		return $this->tempDir;
	}

	protected function removeTempDir(): void {
		if ($this->tempDir === null) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $file) {
			/** @var \SplFileInfo $file */
			if ($file->isDir() && !$file->isLink()) {
				rmdir($file->getPathname());
			} else {
				unlink($file->getPathname());
			}
		}
		rmdir($this->tempDir);
		$this->tempDir = null;
	}

	protected function writeRandomFile(string $path, int $size): string {
		$handle = fopen($path, 'wb');
		$remaining = $size;
		while ($remaining > 0) {
			$chunk = random_bytes(min($remaining, 65536));
			fwrite($handle, $chunk);
			$remaining -= strlen($chunk);
		}
		fclose($handle);
		return hash_file('sha256', $path);
	}
}

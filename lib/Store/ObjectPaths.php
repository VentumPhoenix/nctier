<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store;

/**
 * Remote layout (docs/design.md, section 5.1). All paths are relative to the
 * store root and use forward slashes.
 */
final class ObjectPaths {
	public const MARKER = 'nctier.json';
	public const OBJECTS = 'objects';
	public const TMP = 'tmp';
	public const TRASH = 'trash';
	public const MANIFESTS = 'manifests';
	public const INSTANCES = 'instances';

	public static function assertKey(string $key): void {
		if (preg_match('/^[0-9a-f]{32}$/', $key) !== 1) {
			throw new \InvalidArgumentException('Invalid object key');
		}
	}

	public static function assertDay(string $day): void {
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
			throw new \InvalidArgumentException('Invalid trash day');
		}
	}

	public static function objectDir(string $key): string {
		self::assertKey($key);
		return self::OBJECTS . '/' . substr($key, 0, 2) . '/' . substr($key, 2, 2);
	}

	public static function object(string $key): string {
		return self::objectDir($key) . '/' . $key;
	}

	public static function meta(string $key): string {
		return self::object($key) . '.meta.json';
	}

	public static function trashed(string $key, string $day): string {
		self::assertKey($key);
		self::assertDay($day);
		return self::TRASH . '/' . $day . '/' . $key;
	}

	public static function temporary(string $key): string {
		self::assertKey($key);
		return self::TMP . '/' . $key . '.' . bin2hex(random_bytes(6)) . '.upload';
	}

	public static function newKey(): string {
		return bin2hex(random_bytes(16));
	}

	/**
	 * Validate a relative control-file path: no traversal, no absolute paths.
	 */
	public static function assertRelative(string $path): void {
		if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\')
			|| preg_match('#(^|/)\.\.?(/|$)#', $path) === 1 || str_contains($path, "\0")) {
			throw new \InvalidArgumentException('Invalid relative path: ' . $path);
		}
	}
}

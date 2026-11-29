<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

/**
 * The kinds of files that may move to cold storage (design §8.2).
 *
 * A pattern is a MIME type ("application/zip"), a MIME group ("image/*")
 * or a file name ending ("*.iso"). Endings are needed because Nextcloud
 * knows no MIME type for many large formats (disk images, .xz) and stores
 * them as application/octet-stream.
 *
 * By default the storage hogs move: pictures, videos, archives and disk
 * images. Audio, documents and software can be added on the admin page.
 */
final class FileTypes {
	/** @var array<string, array{patterns: list<string>, default: bool}> */
	public const CATEGORIES = [
		'images' => [
			'patterns' => ['image/*', 'application/x-photoshop'],
			'default' => true,
		],
		'videos' => [
			'patterns' => ['video/*'],
			'default' => true,
		],
		'archives' => [
			'patterns' => ['application/zip', 'application/x-7z-compressed', 'application/x-rar-compressed', 'application/x-tar',
				'application/gzip', 'application/x-bzip2', 'application/zstd', '*.xz'],
			'default' => true,
		],
		'disk-images' => [
			'patterns' => ['application/x-iso9660-image', '*.iso', '*.img', '*.dmg', '*.vmdk', '*.vdi', '*.qcow2', '*.vhd', '*.vhdx'],
			'default' => true,
		],
		'audio' => [
			'patterns' => ['audio/*'],
			'default' => false,
		],
		'documents' => [
			'patterns' => ['application/pdf', 'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint',
				'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
				'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
				'application/vnd.openxmlformats-officedocument.presentationml.presentation',
				'application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.spreadsheet',
				'application/vnd.oasis.opendocument.presentation'],
			'default' => false,
		],
		'software' => [
			'patterns' => ['application/x-ms-dos-executable', 'application/x-msi', 'application/x-deb',
				'application/vnd.android.package-archive', '*.rpm', '*.jar', '*.appimage'],
			'default' => false,
		],
	];

	/**
	 * @return list<string>
	 */
	public static function defaultPatterns(): array {
		$patterns = [];
		foreach (self::CATEGORIES as $category) {
			if ($category['default']) {
				array_push($patterns, ...$category['patterns']);
			}
		}
		return $patterns;
	}

	/**
	 * Does a file of this MIME type and name match one of the patterns?
	 *
	 * @param list<string> $patterns
	 */
	public static function matches(array $patterns, string $mimeType, string $name): bool {
		$mimeType = strtolower($mimeType);
		$name = strtolower($name);
		foreach ($patterns as $pattern) {
			$pattern = strtolower(trim($pattern));
			$extension = self::extension($pattern);
			if ($extension !== null) {
				if (str_ends_with($name, '.' . $extension)) {
					return true;
				}
			} elseif ($pattern === '*' || $pattern === '*/*' || $pattern === $mimeType
				|| (str_ends_with($pattern, '/*') && str_starts_with($mimeType, substr($pattern, 0, -1)))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The file name ending of a "*.ext" pattern, or null for a MIME pattern.
	 */
	public static function extension(string $pattern): ?string {
		$pattern = strtolower(trim($pattern));
		if (preg_match('/^\*?\.([a-z0-9][a-z0-9.+_-]{0,30})$/', $pattern, $match) === 1) {
			return $match[1];
		}
		return null;
	}
}

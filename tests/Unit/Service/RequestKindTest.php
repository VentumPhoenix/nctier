<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Service;

use OCA\NcTier\Service\RequestKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestKindTest extends TestCase {
	/** @return array<string, array{string}> */
	public static function previews(): array {
		return [
			'thumbnail in a folder, the viewer' => ['/core/preview'],
			'preview by path' => ['/core/preview.png'],
			'public share' => ['/apps/files_sharing/publicpreview/AbCdEf123'],
			'public share link' => ['/s/AbCdEf123/preview'],
			'trash' => ['/apps/files_trashbin/preview'],
			'versions' => ['/apps/files_versions/preview'],
			'Photos' => ['/apps/photos/api/v1/preview/42'],
			'Photos, public album' => ['/apps/photos/api/v1/publicPreview/42'],
			'Memories' => ['/apps/memories/api/image/preview/42'],
		];
	}

	/** @return array<string, array{string}> */
	public static function noPreviews(): array {
		return [
			'WebDAV download from a folder called Preview' => ['/dav/files/alice/Preview/a.jpg'],
			'WebDAV download from a folder called thumbnail' => ['/dav/files/alice/thumbnail/a.jpg'],
			'old WebDAV' => ['/webdav/preview/a.jpg'],
			'public WebDAV' => ['/dav/files/AbCdEf123/preview/a.jpg'],
			'the Files app' => ['/apps/files/'],
			'a file in the Files app' => ['/apps/files/files/42'],
			'share download' => ['/s/AbCdEf123/download'],
			'not a route segment of its own' => ['/core/previews'],
			'the preview service worker' => ['/apps/files/preview-service-worker.js'],
			'nothing' => [''],
		];
	}

	#[DataProvider('previews')]
	public function testPreviewRoutesArePreviews(string $path): void {
		self::assertTrue(RequestKind::isPreviewPath($path), $path);
	}

	#[DataProvider('noPreviews')]
	public function testEverythingElseIsNot(string $path): void {
		self::assertFalse(RequestKind::isPreviewPath($path), $path);
	}
}

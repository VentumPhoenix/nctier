<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Service;

use OCA\NcTier\Service\FileTypes;
use PHPUnit\Framework\TestCase;

final class FileTypesTest extends TestCase {
	public function testFileNameEndingsAreRecognised(): void {
		self::assertSame('iso', FileTypes::extension('*.iso'));
		self::assertSame('iso', FileTypes::extension('.ISO'));
		self::assertSame('tar.xz', FileTypes::extension('*.tar.xz'));
		self::assertNull(FileTypes::extension('image/*'));
		self::assertNull(FileTypes::extension('application/zip'));
		self::assertNull(FileTypes::extension('*'));
		self::assertNull(FileTypes::extension('*.'));
		self::assertNull(FileTypes::extension('*.a/b'), 'No paths');
	}

	public function testTheDefaultIsTheStorageHogs(): void {
		$defaults = FileTypes::defaultPatterns();
		foreach (['image/*', 'video/*', 'application/zip', 'application/x-7z-compressed', '*.iso', '*.vmdk'] as $pattern) {
			self::assertContains($pattern, $defaults);
		}
		foreach (['audio/*', 'application/pdf', 'application/x-msi'] as $pattern) {
			self::assertNotContains($pattern, $defaults, $pattern . ' is not moved unless chosen');
		}
	}

	public function testEveryPatternIsValid(): void {
		foreach (FileTypes::CATEGORIES as $id => $category) {
			foreach ($category['patterns'] as $pattern) {
				self::assertTrue(FileTypes::extension($pattern) !== null || preg_match('#^[a-z0-9.+-]+/([a-z0-9.+-]+|\*)$#', $pattern) === 1, $id . ': ' . $pattern);
			}
		}
	}
}

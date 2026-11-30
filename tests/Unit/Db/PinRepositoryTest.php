<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Db;

use OCA\NcTier\Db\PinRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PinRepositoryTest extends TestCase {
	/**
	 * @return array<string, array{string, list<string>, ?string}>
	 */
	public static function paths(): array {
		return [
			'in the folder' => ['files/Keep/a.jpg', ['files/Keep'], 'files/Keep'],
			'deeper in it' => ['files/Keep/x/y/a.jpg', ['files/Keep'], 'files/Keep'],
			'the folder itself' => ['files/Keep', ['files/Keep'], null],
			'a folder that only starts alike' => ['files/Keeper/a.jpg', ['files/Keep'], null],
			'elsewhere' => ['files/Other/a.jpg', ['files/Keep'], null],
			'the root of a storage holds everything' => ['a.jpg', [''], ''],
			'... deeper too' => ['x/y/a.jpg', [''], ''],
			'... but not itself' => ['', [''], null],
			'no pinned folders' => ['files/a.jpg', [], null],
		];
	}

	/**
	 * @param list<string> $folders
	 */
	#[DataProvider('paths')]
	public function testUnder(string $path, array $folders, ?string $expected): void {
		self::assertSame($expected, PinRepository::under($path, $folders));
	}
}

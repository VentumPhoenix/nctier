<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Service;

use OCA\NcTier\Db\ObjectRow;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Service\GcPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every single condition of the deletion rule must be necessary.
 */
final class GcPolicyTest extends TestCase {
	private const DAY = 86400;
	private const NOW = 1_800_000_000;

	/**
	 * @param array<string, mixed> $overrides
	 */
	private static function object(array $overrides = []): ObjectRow {
		$values = array_merge([
			'id' => 1,
			'storeId' => '3f2b8c1e-9d4a-4f6b-8a2c-1e5d7f9b0c3a',
			'objectKey' => str_repeat('a', 32),
			'size' => 100_000,
			'sha256' => str_repeat('0', 64),
			'md5' => str_repeat('0', 32),
			'state' => ObjectState::PRESENT,
			'createdAt' => self::NOW - 100 * self::DAY,
			'verifiedAt' => self::NOW - 100 * self::DAY,
			'lastRefAt' => self::NOW - 90 * self::DAY,
			'lastSeenSweep' => 5,
			'unreferencedSince' => self::NOW - 40 * self::DAY,
			'unreferencedSweep' => 6,
			'trashDay' => null,
			'trashedAt' => null,
			'needsRestore' => false,
			'originFileId' => 42,
		], $overrides);
		return new ObjectRow(...array_values($values));
	}

	public function testEligibleObjectMayBeTrashed(): void {
		$policy = new GcPolicy(30 * self::DAY, 30 * self::DAY);
		self::assertTrue($policy->mayTrash(self::object(), 7, self::NOW, false));
	}

	/**
	 * @return array<string, array{array<string, mixed>, int, bool}>
	 */
	public static function notEligible(): array {
		return [
			'not present' => [['state' => ObjectState::TRASHED], 7, false],
			'uploading' => [['state' => ObjectState::UPLOADING], 7, false],
			'missing' => [['state' => ObjectState::MISSING], 7, false],
			'flagged for restore' => [['needsRestore' => true], 7, false],
			'cached copy relies on it' => [[], 7, true],
			'never found unreferenced' => [['unreferencedSweep' => null, 'unreferencedSince' => null], 7, false],
			'only one sweep so far' => [['unreferencedSweep' => 7], 7, false],
			'seen by this sweep' => [['lastSeenSweep' => 7], 7, false],
			'referenced after first sighting' => [['lastRefAt' => self::NOW - 40 * self::DAY], 7, false],
			'retention not over' => [['unreferencedSince' => self::NOW - 29 * self::DAY], 7, false],
		];
	}

	/**
	 * @param array<string, mixed> $overrides
	 */
	#[DataProvider('notEligible')]
	public function testEveryConditionIsRequired(array $overrides, int $sweepId, bool $hasCachedCopy): void {
		$policy = new GcPolicy(30 * self::DAY, 30 * self::DAY);
		self::assertFalse($policy->mayTrash(self::object($overrides), $sweepId, self::NOW, $hasCachedCopy));
	}

	public function testZeroRetentionStillNeedsTwoSweeps(): void {
		$policy = new GcPolicy(0, 0);
		$object = self::object(['unreferencedSince' => self::NOW, 'unreferencedSweep' => 7]);
		self::assertFalse($policy->mayTrash($object, 7, self::NOW, false));
		self::assertTrue($policy->mayTrash($object, 8, self::NOW, false));
	}

	public function testBecomesUnreferenced(): void {
		$fresh = self::object(['unreferencedSweep' => null, 'unreferencedSince' => null, 'lastSeenSweep' => 6]);
		self::assertTrue(GcPolicy::becomesUnreferenced($fresh, 7, self::NOW, false));
		self::assertFalse(GcPolicy::becomesUnreferenced($fresh, 7, self::NOW, true), 'cached copy');
		self::assertFalse(GcPolicy::becomesUnreferenced(self::object(['unreferencedSweep' => null, 'unreferencedSince' => null, 'lastSeenSweep' => 7]), 7, self::NOW, false), 'seen');
		self::assertFalse(GcPolicy::becomesUnreferenced(self::object(['unreferencedSweep' => null, 'unreferencedSince' => null, 'lastSeenSweep' => 6, 'lastRefAt' => self::NOW]), 7, self::NOW, false), 'referenced in the same second');
		self::assertFalse(GcPolicy::becomesUnreferenced(self::object(), 7, self::NOW, false), 'already recorded');
	}

	public function testPurgeRules(): void {
		$policy = new GcPolicy(30 * self::DAY, 30 * self::DAY);
		$trashed = self::object(['state' => ObjectState::TRASHED, 'trashDay' => '2026-01-01', 'trashedAt' => self::NOW - 31 * self::DAY]);
		self::assertTrue($policy->mayPurge($trashed, self::NOW));
		self::assertFalse($policy->mayPurge(self::object(['state' => ObjectState::TRASHED, 'trashedAt' => self::NOW - 29 * self::DAY]), self::NOW));
		self::assertFalse($policy->mayPurge(self::object(['state' => ObjectState::TRASHED, 'trashedAt' => self::NOW - 31 * self::DAY, 'needsRestore' => true]), self::NOW));
		self::assertFalse($policy->mayPurge(self::object(['state' => ObjectState::PRESENT, 'trashedAt' => self::NOW - 31 * self::DAY]), self::NOW));
	}
}

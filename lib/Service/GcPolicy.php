<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\ObjectRow;
use OCA\NcTier\Db\ObjectState;

/**
 * The deletion rules of design §9.3, as pure functions.
 *
 * An object may only go to the remote trash if two different complete
 * sweeps, at least the retention period apart, found no placeholder for it,
 * nothing referenced it since, and no local cached copy still relies on it.
 */
final class GcPolicy {
	public function __construct(
		private readonly int $retentionSeconds,
		private readonly int $trashSeconds,
	) {
		if ($retentionSeconds < 0 || $trashSeconds < 0) {
			throw new \InvalidArgumentException('Negative retention');
		}
	}

	/**
	 * Should this complete sweep record the object as unreferenced for the first time?
	 */
	public static function becomesUnreferenced(ObjectRow $object, int $sweepId, int $sweepStartedAt, bool $hasCachedCopy): bool {
		return $object->state === ObjectState::PRESENT
			&& !$object->needsRestore
			&& !$hasCachedCopy
			&& $object->unreferencedSweep === null
			&& $object->lastSeenSweep < $sweepId
			&& $object->lastRefAt < $sweepStartedAt;
	}

	/**
	 * May the object be moved to the remote trash after complete sweep $sweepId?
	 */
	public function mayTrash(ObjectRow $object, int $sweepId, int $sweepStartedAt, bool $hasCachedCopy): bool {
		return $object->state === ObjectState::PRESENT
			&& !$object->needsRestore
			&& !$hasCachedCopy
			&& $object->unreferencedSweep !== null
			&& $object->unreferencedSince !== null
			// a different, later sweep did not see it either
			&& $object->unreferencedSweep < $sweepId
			&& $object->lastSeenSweep < $sweepId
			// nothing referenced it after it was first found unreferenced
			&& $object->lastRefAt < $object->unreferencedSince
			// and the retention period has passed between the two sightings
			&& $object->unreferencedSince <= $sweepStartedAt - $this->retentionSeconds;
	}

	/**
	 * May a trashed object be deleted for good?
	 */
	public function mayPurge(ObjectRow $object, int $now): bool {
		return $object->state === ObjectState::TRASHED
			&& !$object->needsRestore
			&& $object->trashedAt !== null
			&& $object->trashedAt <= $now - $this->trashSeconds;
	}
}

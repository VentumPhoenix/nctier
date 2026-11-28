<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Db;

/**
 * Lifecycle of a remote object (docs/design.md, sections 7 and 9).
 */
final class ObjectState {
	/** Upload started; never referenced by a placeholder. */
	public const UPLOADING = 0;
	/** Verified on the remote store; may be referenced. */
	public const PRESENT = 1;
	/** Garbage collection is moving it to remote trash right now. */
	public const TRASHING = 2;
	/** In remote trash; restorable until purged. */
	public const TRASHED = 3;
	/** Purged from the store, or a failed upload that was removed. */
	public const DELETED = 4;
	/** Expected on the store but not found there (audit finding). */
	public const MISSING = 5;

	public static function name(int $state): string {
		return match ($state) {
			self::UPLOADING => 'uploading',
			self::PRESENT => 'present',
			self::TRASHING => 'trashing',
			self::TRASHED => 'trashed',
			self::DELETED => 'deleted',
			self::MISSING => 'missing',
			default => 'unknown(' . $state . ')',
		};
	}
}

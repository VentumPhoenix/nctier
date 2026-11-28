<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store;

use OCA\NcTier\Stream\RangeReader;

/**
 * A cold-tier backend (SFTP, S3, local directory).
 *
 * Contract every implementation must keep (docs/design.md, sections 2 and 5):
 *  - objects are written once under a fresh key and never overwritten
 *  - upload() returns only after the object has been verified on the remote side
 *  - no method deletes an object except the trash/purge methods and
 *    deleteUnreferenced(), which callers only use for objects that were never
 *    referenced by a placeholder
 */
interface RemoteStore {
	public function type(): string;

	/** Human-readable location without secrets, for logs and the admin page. */
	public function describe(): string;

	/** @throws StoreUnavailableException */
	public function ping(): void;

	public function capabilities(): StoreCapabilities;

	/**
	 * Read a small control file (marker, heartbeat, manifest) relative to the root.
	 *
	 * @return string|null null if it does not exist
	 */
	public function readFile(string $relativePath): ?string;

	/** Create or atomically replace a small control file relative to the root. */
	public function writeFile(string $relativePath, string $data): void;

	/**
	 * Names of the entries directly in the store root ([] if the root does not exist).
	 *
	 * @return list<string>
	 */
	public function listRoot(): array;

	/** Create the root and the fixed directory layout. */
	public function initializeLayout(): void;

	/**
	 * Upload and verify one object.
	 *
	 * @throws \OCA\NcTier\Stream\SourceChangedException if the local file changed while reading
	 * @throws VerificationFailedException if the remote copy is not identical (nothing is left behind)
	 * @throws StoreException
	 */
	public function upload(string $key, UploadSource $source): UploadResult;

	/** @return ObjectStat|null null if the object does not exist */
	public function stat(string $key): ?ObjectStat;

	/**
	 * Check that an object exists and matches. With $deep, the store hashes the
	 * object on the remote side if it can.
	 *
	 * @throws VerificationFailedException
	 * @throws StoreException
	 */
	public function verify(string $key, int $size, string $sha256, string $md5, bool $deep): void;

	public function rangeReader(string $key): RangeReader;

	public function moveToTrash(string $key, string $day): void;

	public function restoreFromTrash(string $key, string $day): void;

	public function purgeTrashed(string $key, string $day): void;

	/** Delete an object that was never referenced (failed or abandoned upload). */
	public function deleteUnreferenced(string $key): void;

	/**
	 * @return \Generator<int, ObjectStat>
	 */
	public function iterateObjects(): \Generator;

	/** Remove abandoned temporary uploads; returns how many were removed. */
	public function cleanupTemporary(int $olderThanSeconds): int;
}

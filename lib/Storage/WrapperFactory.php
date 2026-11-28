<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Storage;

use OC\Files\Storage\Local;
use OCA\NcTier\Service\TieringContext;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;

/**
 * Decides which mounts get the TieringWrapper (design §6.1).
 */
class WrapperFactory {
	public const WRAPPER_NAME = 'nctier';
	/** Higher priorities are applied first, i.e. closer to the physical storage. */
	public const PRIORITY = 100;

	public function __construct(
		private readonly TieringContext $context,
	) {
	}

	public function wrap(string $mountPoint, IStorage $storage, IMountPoint $mount): IStorage {
		// Shares reach the owner's storage, which carries its own wrapper.
		// Checked first: it is cheap and avoids initialising the share.
		if ($mount->getMountType() === 'shared') {
			return $storage;
		}
		if ($storage->instanceOfStorage(TieringWrapper::class)) {
			return $storage;
		}
		// Only storages backed by the server's own file system can hold placeholders.
		if (!$storage->instanceOfStorage(Local::class)) {
			return $storage;
		}
		return new TieringWrapper([
			'storage' => $storage,
			'nctier' => $this->context,
			'nctier_root' => $mountPoint === '/',
		]);
	}
}

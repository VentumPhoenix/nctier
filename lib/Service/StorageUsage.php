<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\ObjectRepository;
use OCP\IConfig;

/**
 * Where the data is, for the admin page: the files in the users' folders by
 * place, the disk of the data directory, and what nctier keeps on the NAS.
 * From the database and the local disk only, so the page loads while the NAS
 * is offline.
 */
class StorageUsage {
	public function __construct(
		private readonly FileIndex $index,
		private readonly ObjectRepository $objects,
		private readonly Settings $settings,
		private readonly IConfig $config,
	) {
	}

	/**
	 * @return array{
	 *     userFiles: array{hot: int, cached: int, cold: int, elsewhere: int},
	 *     server: ?array{total: int, free: int},
	 *     nas: array{present: int, trashed: int},
	 * }
	 */
	public function summary(): array {
		$inFolders = $this->index->statisticsOfUserFolders();
		$cached = $inFolders['cached'] ?? 0;
		$cold = $inFolders['cold'] ?? 0;
		$everywhere = $this->index->statistics();
		$dataDirectory = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
		$total = @disk_total_space($dataDirectory);
		$free = @disk_free_space($dataDirectory);
		// Rows of a store used before stay; they are not on this NAS.
		$objects = $this->objects->statistics($this->settings->storeId());
		return [
			'userFiles' => [
				// Only on this server: whatever is neither cold nor a local copy.
				'hot' => max(0, $this->index->sizeOfUserFolders() - $cached - $cold),
				// On this server and on the NAS.
				'cached' => $cached,
				// Only on the NAS.
				'cold' => $cold,
				// Cold files and local copies in group folders and other
				// storages, which the three above leave out.
				'elsewhere' => max(0, ($everywhere['cached']['bytes'] ?? 0) + ($everywhere['cold']['bytes'] ?? 0) - $cached - $cold),
			],
			'server' => $total === false || $free === false ? null : ['total' => (int)$total, 'free' => (int)$free],
			'nas' => [
				'present' => $objects['present']['bytes'] ?? 0,
				'trashed' => $objects['trashed']['bytes'] ?? 0,
			],
		];
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Db\FileState;
use OCA\NcTier\Store\ObjectPaths;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Writes a manifest of all tiered files to the store (design §10.4), so the
 * cold data can be put back into a folder tree even if the Nextcloud server
 * and its database are lost: one JSON line per file with owner, path, size,
 * mtime, SHA-256 and object key, gzip-compressed.
 */
class ManifestService {
	private const BATCH = 1000;

	public function __construct(
		private readonly Settings $settings,
		private readonly StoreProvider $stores,
		private readonly StoreIdentity $identity,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * @return int number of files listed
	 */
	public function write(): int {
		$storeId = $this->settings->storeId();
		// A read-only clone must not replace the manifest of the instance
		// that owns the store: it is that instance's disaster-recovery list.
		if ($storeId === null || $this->settings->readOnlyStore()) {
			return 0;
		}
		$store = $this->stores->store();
		$this->identity->assertMatches($store);

		$temp = tmpfile();
		if ($temp === false) {
			throw new \RuntimeException('Cannot create a temporary file for the manifest');
		}
		$gzip = deflate_init(ZLIB_ENCODING_GZIP);
		$count = 0;
		$after = 0;
		do {
			$rows = $this->page($storeId, $after);
			foreach ($rows as $row) {
				$after = (int)$row['fileid'];
				$owner = str_starts_with((string)$row['storage_string'], 'home::') ? substr((string)$row['storage_string'], 6) : null;
				$line = json_encode([
					'owner' => $owner,
					'path' => (string)$row['path'],
					'size' => (int)$row['size'],
					'mtime' => (int)$row['mtime'],
					'sha256' => (string)$row['sha256'],
					'key' => (string)$row['object_key'],
					'state' => FileState::name((int)$row['state']),
				], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
				fwrite($temp, deflate_add($gzip, $line, ZLIB_NO_FLUSH));
				$count++;
			}
		} while (count($rows) === self::BATCH);
		fwrite($temp, deflate_add($gzip, '', ZLIB_FINISH));
		rewind($temp);
		$data = stream_get_contents($temp);
		fclose($temp);

		$name = ObjectPaths::MANIFESTS . '/' . gmdate('Y-m-d') . '.jsonl.gz';
		$store->writeFile($name, (string)$data);
		$store->writeFile(ObjectPaths::MANIFESTS . '/latest.txt', basename($name) . "\n");
		return $count;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function page(string $storeId, int $afterFileId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('n.fileid', 'n.state', 'f.path', 'f.size', 'f.mtime', 's.id AS storage_string', 'o.sha256', 'o.object_key')
			->from('nctier_files', 'n')
			->innerJoin('n', 'nctier_objects', 'o', $qb->expr()->eq('o.id', 'n.object_id'))
			->innerJoin('n', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'n.fileid'))
			->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
			->where($qb->expr()->eq('o.store_id', $qb->createNamedParameter($storeId)))
			// A file changed since it was tiered no longer holds that object
			// (its row goes at the next sweep): listing it would restore old
			// content under its current name.
			->andWhere($qb->expr()->eq('f.size', 'n.local_size'))
			->andWhere($qb->expr()->eq('f.storage_mtime', 'n.local_mtime'))
			->andWhere($qb->expr()->gt('n.fileid', $qb->createNamedParameter($afterFileId, IQueryBuilder::PARAM_INT)))
			->orderBy('n.fileid', 'ASC')
			->setMaxResults(self::BATCH);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return $rows;
	}
}

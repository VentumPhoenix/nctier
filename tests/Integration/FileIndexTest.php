<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCP\Server;

/**
 * Writing the index (table nctier_files) on every supported database.
 */
final class FileIndexTest extends IntegrationTestCase {
	private const FILE_ID = 2_000_000_000;

	protected function tearDown(): void {
		Server::get(FileIndex::class)->delete(self::FILE_ID);
		parent::tearDown();
	}

	/**
	 * put() creates the row, overwrites every column of it, and also takes
	 * the same values again: always one row, as last written.
	 */
	public function testPutCreatesAndOverwritesTheRow(): void {
		$index = Server::get(FileIndex::class);
		$index->delete(self::FILE_ID);

		$index->put(self::FILE_ID, 7, FileState::CACHED, 3, 1000, 1_700_000_000, 42, 1_700_000_100, 1_700_000_200);
		$row = $index->get(self::FILE_ID);
		self::assertNotNull($row);
		self::assertSame([7, FileState::CACHED, 3, 1000, 1_700_000_000, 42, 1_700_000_100, 1_700_000_200],
			[$row->objectId, $row->state, $row->storageId, $row->localSize, $row->localMtime, $row->localInode, $row->cachedAt, $row->updatedAt]);

		$index->put(self::FILE_ID, 8, FileState::COLD, 4, 2000, 1_700_001_000, 0, null, 1_700_001_200);
		$row = $index->get(self::FILE_ID);
		self::assertNotNull($row);
		self::assertSame([8, FileState::COLD, 4, 2000, 1_700_001_000, 0, null, 1_700_001_200],
			[$row->objectId, $row->state, $row->storageId, $row->localSize, $row->localMtime, $row->localInode, $row->cachedAt, $row->updatedAt]);

		$index->put(self::FILE_ID, 8, FileState::COLD, 4, 2000, 1_700_001_000, 0, null, 1_700_001_200);
		self::assertEquals($row, $index->get(self::FILE_ID), 'The same values again');
		self::assertSame(1, $this->rowsFor(self::FILE_ID));
	}

	private function rowsFor(int $fileId): int {
		$qb = Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from('nctier_files')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}

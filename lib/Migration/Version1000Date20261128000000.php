<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Initial schema (docs/design.md, section 11).
 *
 * Booleans are stored as SMALLINT and all timestamps as Unix seconds, which
 * keeps the schema portable across MySQL/MariaDB, PostgreSQL, SQLite and Oracle.
 */
class Version1000Date20261128000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('nctier_objects')) {
			$table = $schema->createTable('nctier_objects');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('store_id', Types::STRING, ['notnull' => true, 'length' => 36]);
			$table->addColumn('object_key', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('size', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('sha256', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$table->addColumn('md5', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$table->addColumn('state', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('verified_at', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('last_ref_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('last_seen_sweep', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('unreferenced_since', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('unreferenced_sweep', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('trash_day', Types::STRING, ['notnull' => false, 'length' => 10]);
			$table->addColumn('trashed_at', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('needs_restore', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('origin_fileid', Types::BIGINT, ['notnull' => false]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['store_id', 'object_key'], 'nctier_obj_key');
			$table->addIndex(['state'], 'nctier_obj_state');
		}

		if (!$schema->hasTable('nctier_files')) {
			$table = $schema->createTable('nctier_files');
			$table->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$table->addColumn('object_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$table->addColumn('state', Types::SMALLINT, ['notnull' => true]);
			$table->addColumn('storage_id', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('local_size', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('local_mtime', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('local_inode', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('cached_at', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['fileid']);
			$table->addIndex(['object_id'], 'nctier_files_obj');
			$table->addIndex(['state', 'updated_at'], 'nctier_files_state');
		}

		if (!$schema->hasTable('nctier_access')) {
			$table = $schema->createTable('nctier_access');
			$table->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$table->addColumn('last_access', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['fileid']);
		}

		if (!$schema->hasTable('nctier_queue')) {
			$table = $schema->createTable('nctier_queue');
			$table->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$table->addColumn('requested_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('attempts', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('next_attempt_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('last_error', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->setPrimaryKey(['fileid']);
			$table->addIndex(['next_attempt_at'], 'nctier_queue_next');
		}

		if (!$schema->hasTable('nctier_runs')) {
			$table = $schema->createTable('nctier_runs');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('started_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('finished_at', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('nonce', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$table->addColumn('stats', Types::TEXT, ['notnull' => false]);
			$table->addColumn('error', Types::TEXT, ['notnull' => false]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['kind', 'started_at'], 'nctier_runs_kind');
		}

		if (!$schema->hasTable('nctier_log')) {
			$table = $schema->createTable('nctier_log');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('ts', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('fileid', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('object_id', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('action', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('details', Types::TEXT, ['notnull' => false]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['ts'], 'nctier_log_ts');
			$table->addIndex(['fileid'], 'nctier_log_file');
		}

		if (!$schema->hasTable('nctier_leases')) {
			$table = $schema->createTable('nctier_leases');
			$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('owner', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('expires_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['name']);
		}

		return $schema;
	}
}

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
 * Files and folders that users keep local: never moved to cold storage
 * (design §8.5).
 */
class Version1001Date20261129000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('nctier_pins')) {
			return null;
		}
		$table = $schema->createTable('nctier_pins');
		$table->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->setPrimaryKey(['fileid']);
		return $schema;
	}
}

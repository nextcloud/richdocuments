<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Repair the version column in richdocuments_wopi when its length or default differ from the defined state
 */
class Version13000Date20261221000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('richdocuments_wopi')) {
			return null;
		}

		$table = $schema->getTable('richdocuments_wopi');

		if (!$table->hasColumn('version')) {
			return null;
		}

		$column = $table->getColumn('version');

		if ($column->getType()->getName() === 'string'
			&& $column->getLength() === 1024
			&& (string)$column->getDefault() === '0') {
			return null;
		}

		$table->modifyColumn('version', [
			'type' => Types::STRING,
			'notnull' => false,
			'length' => 1024,
			'default' => '0',
		]);

		return $schema;
	}
}

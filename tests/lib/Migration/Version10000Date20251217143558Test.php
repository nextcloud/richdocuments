<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Migration;

use OCA\Richdocuments\Migration\Version10000Date20251217143558;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\DB\Schema\IColumn;
use OCP\DB\Schema\ITable;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class Version10000Date20251217143558Test extends TestCase {
	private const TABLE_NAME = 'richdocuments_wopi';
	private const COLUMN_NAME = 'version';

	/** @var array<string, array<string, mixed>> */
	private array $modifiedColumns = [];

	public function testLegacyVarcharColumnIsCorrected(): void {
		$table = $this->tableWithColumn($this->column(ColumnType::String, 255, null));
		$schema = $this->schemaWithTable($table);

		$this->assertSame($schema, $this->runChangeSchema($schema));

		$change = $this->modifiedColumn();
		$this->assertSame(Types::STRING, $change['type']);
		$this->assertFalse($change['notnull']);
		$this->assertSame(1024, $change['length']);
		$this->assertSame('0', $change['default']);
	}

	public function testIntegerColumnIsConverted(): void {
		$table = $this->tableWithColumn($this->column(ColumnType::Integer, 11, null));
		$schema = $this->schemaWithTable($table);

		$this->assertSame($schema, $this->runChangeSchema($schema));

		$change = $this->modifiedColumn();
		$this->assertSame(Types::STRING, $change['type']);
		$this->assertSame(1024, $change['length']);
		$this->assertSame('0', $change['default']);
	}

	public function testCorrectColumnIsLeftAlone(): void {
		$table = $this->tableWithColumn($this->column(ColumnType::String, 1024, '0'));
		$schema = $this->schemaWithTable($table);

		$this->assertNull($this->runChangeSchema($schema));
		$this->assertSame([], $this->modifiedColumns);
	}

	public function testVarcharWithNullDefaultIsCorrected(): void {
		$table = $this->tableWithColumn($this->column(ColumnType::String, 1024, null));
		$schema = $this->schemaWithTable($table);

		$this->assertSame($schema, $this->runChangeSchema($schema));

		$change = $this->modifiedColumn();
		$this->assertSame(1024, $change['length']);
		$this->assertSame('0', $change['default']);
	}

	public function testStringColumnWithUnknownLengthIsCorrected(): void {
		$table = $this->tableWithColumn($this->column(ColumnType::String, null, '0'));
		$schema = $this->schemaWithTable($table);

		$this->assertSame($schema, $this->runChangeSchema($schema));

		$change = $this->modifiedColumn();
		$this->assertSame(1024, $change['length']);
	}

	public function testMissingTableIsSkipped(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with(self::TABLE_NAME)->willReturn(false);

		$this->assertNull($this->runChangeSchema($schema));
	}

	public function testMissingColumnIsSkipped(): void {
		$table = $this->createMock(ITable::class);
		$table->method('hasColumn')->with(self::COLUMN_NAME)->willReturn(false);
		$schema = $this->schemaWithTable($table);

		$this->assertNull($this->runChangeSchema($schema));
	}

	private function column(ColumnType $type, ?int $length, mixed $default): IColumn {
		$column = $this->createMock(IColumn::class);
		$column->method('getType')->willReturn($type);
		$column->method('getLength')->willReturn($length);
		$column->method('getDefault')->willReturn($default);
		return $column;
	}

	private function tableWithColumn(IColumn $column): ITable {
		$table = $this->createMock(ITable::class);
		$table->method('hasColumn')->with(self::COLUMN_NAME)->willReturn(true);
		$table->method('getColumn')->with(self::COLUMN_NAME)->willReturn($column);
		$table->method('modifyColumn')->willReturnCallback(
			function (string $name, array $options) use ($table): ITable {
				$this->modifiedColumns[$name] = $options;
				return $table;
			}
		);
		return $table;
	}

	private function schemaWithTable(ITable $table): ISchemaWrapper {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with(self::TABLE_NAME)->willReturn(true);
		$schema->method('getTable')->with(self::TABLE_NAME)->willReturn($table);
		return $schema;
	}

	/** @return array<string, mixed> */
	private function modifiedColumn(): array {
		$this->assertArrayHasKey(self::COLUMN_NAME, $this->modifiedColumns);
		return $this->modifiedColumns[self::COLUMN_NAME];
	}

	private function runChangeSchema(ISchemaWrapper $schema): ?ISchemaWrapper {
		$migration = new Version10000Date20251217143558();
		return $migration->changeSchema(
			$this->createMock(IOutput::class),
			static fn (): ISchemaWrapper => $schema,
			[],
		);
	}
}

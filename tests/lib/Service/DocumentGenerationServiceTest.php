<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Service;

use OCA\Richdocuments\Service\DocumentGenerationService;
use OCA\Richdocuments\Service\RemoteService;
use OCA\Richdocuments\TaskProcessing\TextToSpreadsheetProvider;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\ISynchronousWatermarkingProvider;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DocumentGenerationServiceTest extends TestCase {
	private IManager&MockObject $taskProcessingManager;
	private RemoteService&MockObject $remoteService;
	private IL10N&MockObject $l10n;
	private DocumentGenerationService $service;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->taskProcessingManager = $this->createMock(IManager::class);
		$this->remoteService = $this->createMock(RemoteService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->service = new DocumentGenerationService(
			$this->taskProcessingManager,
			$this->remoteService,
			$this->l10n,
		);
	}

	private function mockTaskOutput(string $output): void {
		$task = new Task(TextToText::ID, [], 'richdocuments', 'user');
		$task->setOutput(['output' => $output]);
		$this->taskProcessingManager->method('runTask')->willReturn($task);
	}

	public function testSpreadsheetCsvConversionUsesSemicolonSeparator(): void {
		// SPREADSHEET_PROMPT asks the model for semicolon-separated columns,
		// so the import filter must split on ';' (59), not ',' (44).
		$this->mockTaskOutput("Pen;10;12.50\nPencil;5;0.80\n");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->anything(),
				'xlsx',
				$this->callback(function (array $options): bool {
					return ($options['infilterOptions'] ?? '') === '59,34,76,1';
				})
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkAppendsAiNoteRow(): void {
		$this->mockTaskOutput("Item;Qty\nPens;10\n");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return str_ends_with(
						stream_get_contents($stream),
						"Pens;10\n\n\"This document was generated using Artificial Intelligence\"\n"
					);
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkAfterUnclosedFieldStaysASeparateRow(): void {
		// Truncated output can end inside a quoted field; the field is closed
		// so the cell content survives and the note stays a separate row.
		$this->mockTaskOutput("Item;Qty\nPens;\"Black ink");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return str_ends_with(
						stream_get_contents($stream),
						"Pens;\"Black ink\"\n\n\"This document was generated using Artificial Intelligence\"\n"
					);
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkLeavesOneEmptyRowAfterRepairedOutput(): void {
		// Repaired output can still end with a newline — the trailing row
		// terminator. Without trimming it before appending, the note ends up
		// two empty rows below the data instead of one.
		$this->mockTaskOutput("Item;Qty\n\"Pens;10\nPaper;20\n");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return str_ends_with(
						stream_get_contents($stream),
						"Paper;20\n\n\"This document was generated using Artificial Intelligence\"\n"
					);
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkKeepsRowsAfterUnclosedField(): void {
		// An unterminated quote mid-file: closing it would merge the row's
		// columns and every following row into one cell — Calc recovers them
		// when the quote never closes. Dropping the quote keeps the column
		// boundaries of the broken row, the following rows and the note.
		$this->mockTaskOutput("Item;Qty\n\"Pens;10\nPaper;20\nStaples;30\n");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return str_contains(
						stream_get_contents($stream),
						"Pens;10\nPaper;20\nStaples;30\n"
					);
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkKeepsSemicolonsOfTruncatedFinalField(): void {
		// A truncated final field may itself contain semicolons — they belong
		// inside the cell, so the field must be closed rather than dropped,
		// or `refillable` would spill into a third column on import.
		$this->mockTaskOutput("Item;Notes\nPens;\"Black ink; refillable");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return str_ends_with(
						stream_get_contents($stream),
						"Pens;\"Black ink; refillable\"\n\n\"This document was generated using Artificial Intelligence\"\n"
					);
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkClosesAmbiguousFinalRowQuote(): void {
		// The same bytes can be a truncated quoted field or a stray noise
		// quote — nothing tells them apart. Closing keeps the text inside its
		// cell and only risks an incomplete row, while dropping could scatter
		// semicolon-separated text across columns under the wrong headers.
		$this->mockTaskOutput("Item;Qty\nPens;10\n\"Staples;30");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return str_ends_with(
						stream_get_contents($stream),
						"Pens;10\n\"Staples;30\"\n\n\"This document was generated using Artificial Intelligence\"\n"
					);
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkClosesTruncatedFieldBeforeUnwrittenColumn(): void {
		// Generation stops inside a quoted cell before the Qty column was
		// written. Dropping the opening quote would match the header width
		// only by coincidence: `refillable` would land under Qty even though
		// it belongs to the Notes cell. The text must stay in one cell.
		$this->mockTaskOutput("Item;Notes;Qty\nPens;\"Black ink; refillable");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return str_ends_with(
						stream_get_contents($stream),
						"Pens;\"Black ink; refillable\"\n\n\"This document was generated using Artificial Intelligence\"\n"
					);
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkKeepsRowsAfterCarriageReturn(): void {
		// Bare carriage returns are record breaks too: rows after the stray
		// quote must survive instead of merging into one cell.
		$this->mockTaskOutput("Item;Qty\r\"Pens;10\rPaper;20\r");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return str_ends_with(
						stream_get_contents($stream),
						"Pens;10\rPaper;20\n\n\"This document was generated using Artificial Intelligence\"\n"
					);
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkAfterSpaceBeforeUnclosedField(): void {
		// Calc tolerates a space before a field's opening quote, so a truncated
		// `; "value` still opens a quoted field that must be closed first.
		$this->mockTaskOutput("Item;Qty\nPens; \"Black ink");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return str_ends_with(
						stream_get_contents($stream),
						"Pens; \"Black ink\"\n\n\"This document was generated using Artificial Intelligence\"\n"
					);
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkAfterLiteralQuoteInUnquotedField(): void {
		// A literal quote mid-field (e.g. an inch mark) is not a field start;
		// no closing quote may be added or the last value is corrupted. The
		// doubled quote in the first row is an escaped literal inside its
		// quoted field: the row must pass through byte-exact.
		$this->mockTaskOutput("Item;Qty\n\"12\"\" ruler\";10\nPens;12\" ruler");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return stream_get_contents($stream) === "Item;Qty\n\"12\"\" ruler\";10\nPens;12\" ruler\n\n\"This document was generated using Artificial Intelligence\"\n";
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWatermarkClosesTruncatedFieldAfterMultilineCell(): void {
		// Embedded newlines inside a properly closed quoted cell are content,
		// not record breaks: the scan must traverse the multiline cell without
		// treating them as row starts, then close the truncation that follows.
		$this->mockTaskOutput("Item;Notes\nPens;\"Black ink\nrefillable\";10\nStaples;\"30");

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(function ($stream): bool {
					return stream_get_contents($stream) === "Item;Notes\nPens;\"Black ink\nrefillable\";10\nStaples;\"30\"\n\n\"This document was generated using Artificial Intelligence\"\n";
				}),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx');
	}

	public function testSpreadsheetWithoutWatermarkLeavesCsvUnchanged(): void {
		$csv = "Item;Qty\nPens;10\n";
		$this->mockTaskOutput($csv);

		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(fn ($stream): bool => stream_get_contents($stream) === $csv),
				'xlsx',
				$this->anything(),
			);

		$this->service->generateSpreadSheetDocument('user', 'Office equipment list', 'xlsx', false);
	}

	public function testSpreadsheetProviderForwardsWatermarkFlag(): void {
		$provider = new TextToSpreadsheetProvider($this->service, $this->l10n);
		$this->assertInstanceOf(ISynchronousWatermarkingProvider::class, $provider);

		$this->mockTaskOutput("Item;Qty\nPens;10\n");
		$this->remoteService->expects($this->once())
			->method('convertTo')
			->with(
				'document.csv',
				$this->callback(fn ($stream): bool => !str_contains(stream_get_contents($stream), 'Artificial Intelligence')),
				'xlsx',
				$this->anything(),
			);

		$provider->process('user', ['text' => 'Office equipment list'], fn (float $progress) => true, false);
	}
}

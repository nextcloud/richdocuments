<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments;

use OCA\Richdocuments\Service\DocumentGenerationService;
use OCA\Richdocuments\Service\RemoteService;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DocumentGenerationServiceTest extends TestCase {
	private IManager&MockObject $taskProcessingManager;
	private RemoteService&MockObject $remoteService;
	private IL10N&MockObject $l10n;
	private DocumentGenerationService $service;

	public function setUp(): void {
		parent::setUp();
		$this->taskProcessingManager = $this->createMock(IManager::class);
		$this->remoteService = $this->createMock(RemoteService::class);
		$this->l10n = $this->createMock(IL10N::class);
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
}

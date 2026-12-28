<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Service;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use OCA\Richdocuments\AppInfo\Application;
use OCA\Richdocuments\TaskProcessing\TextToDocumentProvider;
use OCA\Richdocuments\TaskProcessing\TextToSpreadsheetProvider;
use OCP\IL10N;
use OCP\TaskProcessing\Exception\Exception;
use OCP\TaskProcessing\Exception\PreConditionNotMetException;
use OCP\TaskProcessing\Exception\UnauthorizedException;
use OCP\TaskProcessing\Exception\ValidationException;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use RuntimeException;

readonly class DocumentGenerationService {
	public const TEXT_PROMPT = <<<EOF
Generate a markdown document with titles, paragraphs, bullet points and tables if needed.
Write the document in the same language as the description.

Here is the document description:
EOF;

	public const SPREADSHEET_PROMPT = <<<EOF
Generate a CSV spreadsheet. Use the semicolon as a column separator.
Write the CSV content in the same language as the description.

Here is the CSV spreadsheet description:
EOF;

	public function __construct(
		private IManager $taskProcessingManager,
		private RemoteService $remoteService,
		private IL10N $l10n,
	) {
	}

	public function generateTextDocument(?string $userId, string $description, string $targetFormat = TextToDocumentProvider::DEFAULT_TARGET_FORMAT, bool $includeWatermark = true) {
		$prompt = self::TEXT_PROMPT;
		$taskInput = $prompt . "\n\n" . $description;
		$markdownContent = $this->runTextToTextTask($taskInput, $userId);
		$converter = new GithubFlavoredMarkdownConverter();
		$markdownContentWithAiNote = $includeWatermark ? $markdownContent . "\n\n" . $this->l10n->t('This document was generated using Artificial Intelligence') : $markdownContent;
		$htmlContent = $converter->convert($markdownContentWithAiNote)->getContent();
		$htmlStream = $this->stringToStream($htmlContent);

		return $this->remoteService->convertTo('document.html', $htmlStream, $targetFormat);
	}

	public function generateSpreadSheetDocument(?string $userId, string $description, string $targetFormat = TextToSpreadsheetProvider::DEFAULT_TARGET_FORMAT, bool $includeWatermark = true) {
		$prompt = self::SPREADSHEET_PROMPT;
		$taskInput = $prompt . "\n\n" . $description;
		$csvContent = $this->runTextToTextTask($taskInput, $userId);
		if ($includeWatermark) {
			// The spreadsheet's footnote: a last row holding the AI note in column A.
			// Truncated output can end inside a quoted field; close it first so the
			// note row is not absorbed into the last data cell.
			$aiNote = '"' . str_replace('"', '""', $this->l10n->t('This document was generated using Artificial Intelligence')) . '"';
			if (self::csvEndsInsideQuotedField($csvContent)) {
				$csvContent .= '"';
			} else {
				$csvContent = rtrim($csvContent, "\r\n");
			}
			$csvContent .= "\n\n" . $aiNote . "\n";
		}
		$csvStream = $this->stringToStream($csvContent);

		// Passing these will ensure the CSV is correctly
		// parsed into a spreadsheet
		$conversionOptions = [
			// Sets the input filter to use the following:
			//      59 - ; (semicolon) as the field separator, as requested in SPREADSHEET_PROMPT
			//      34 - " (double quote) as the text delimiter
			//      76 - UTF-8 as the character set
			//       1 - Start at line one of the input
			'infilterOptions' => '59,34,76,1',
		];

		return $this->remoteService->convertTo('document.csv', $csvStream, $targetFormat, $conversionOptions);
	}

	/**
	 * Whether the CSV ends inside a quoted field. Quotes only delimit a field
	 * at a field start (after ';' or a record break); inside a quoted field
	 * a doubled quote is literal, anything else is literal data.
	 */
	private static function csvEndsInsideQuotedField(string $csv): bool {
		$inQuotedField = false;
		$atFieldStart = true;
		$length = strlen($csv);
		for ($i = 0; $i < $length; $i++) {
			$char = $csv[$i];
			if ($inQuotedField) {
				if ($char === '"') {
					if ($i + 1 < $length && $csv[$i + 1] === '"') {
						$i++;
					} else {
						$inQuotedField = false;
					}
				}
			} elseif ($atFieldStart && $char === '"') {
				$inQuotedField = true;
				$atFieldStart = false;
			} elseif ($char === ';' || $char === "\n" || $char === "\r") {
				$atFieldStart = true;
			} elseif ($char !== "\r" && $char !== ' ') {
				// Calc tolerates spaces before a field's opening quote
				$atFieldStart = false;
			}
		}
		return $inQuotedField;
	}

	private function runTextToTextTask(string $input, ?string $userId): string {
		$task = new Task(
			TextToText::ID,
			['input' => $input],
			Application::APPNAME,
			$userId,
		);
		try {
			$task = $this->taskProcessingManager->runTask($task);
		} catch (PreConditionNotMetException|UnauthorizedException|ValidationException|Exception $e) {
			throw new RuntimeException($e->getMessage(), $e->getCode(), $e);
		}
		$taskOutput = $task->getOutput();
		if ($taskOutput === null) {
			$taskId = $task->getId();
			throw new RuntimeException("Task with id $taskId does not have any output");
		}

		/** @var string $taskOutputString */
		$taskOutputString = $taskOutput['output'];

		return $taskOutputString;
	}

	private function stringToStream(string $text) {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, $text);
		rewind($stream);
		return $stream;
	}
}

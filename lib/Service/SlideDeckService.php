<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Service;

use OCA\Richdocuments\AppInfo\Application;
use OCA\Richdocuments\TaskProcessing\Presentation\LayoutType;
use OCA\Richdocuments\TaskProcessing\Presentation\Presentation;
use OCA\Richdocuments\TaskProcessing\Presentation\Slides\TitleContentSlide;
use OCA\Richdocuments\TaskProcessing\Presentation\Slides\TitleSlide;
use OCA\Richdocuments\TemplateManager;
use OCP\IConfig;
use OCP\IL10N;
use OCP\TaskProcessing\Exception\Exception;
use OCP\TaskProcessing\Exception\PreConditionNotMetException;
use OCP\TaskProcessing\Exception\UnauthorizedException;
use OCP\TaskProcessing\Exception\ValidationException;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use RuntimeException;

readonly class SlideDeckService {
	public const PROMPT = <<<EOF
Draft a presentation with slides based on the following JSON.
Replace the title, subtitle, and content with your own.
If the content is an array of bullet point strings, replace them as necessary and always use at least four of them. Do not place any dot (.) or hyphen (-) before the bullet points.
Choose one of the following three presentation styles and replace the "presentationStyle" field with your choice: security, pitch, triangle
Security is dark and serious, pitch is light and playful, and triangle is light and geometric.
The slide titles should not contain more than three words.
Use the following JSON structure for your entire output.
Output 5 or more of the JSON objects, and use each of them at least once.
Output only the JSON array:

```
[
    {
        "layout": 0,
        "title": "Presentation title",
        "subtitle": "Presentation subtitle"
    },
	{
		"layout": 1,
		"title": "Slide title",
		"content": "Paragraph or other longer text"
	},
	{
		"layout": 1,
		"title": "Slide title",
		"content": [
			"Bullet point one",
			"Bullet point two",
			"Bullet point three",
			"Bullet point four"
		]
	},
	{ "presentationStyle": "" }
]
```

Only output the JSON array. Do not wrap it with spaces, new lines or backticks (`).

Here is the presentation text:
EOF;

	public function __construct(
		private IManager $taskProcessingManager,
		private TemplateManager $templateManager,
		private RemoteService $remoteService,
		private IConfig $config,
		private IL10N $l10n,
	) {
	}

	public function generateSlideDeck(?string $userId, string $presentationText, bool $includeWatermark = true) {
		$rawModelOutput = $this->runLLMQuery($userId, $presentationText);

		$ooxml = $this->config->getAppValue(Application::APPNAME, 'doc_format', 'ooxml') === 'ooxml';
		$format = $ooxml ? 'pptx' : 'odp';

		try {
			[$presentationStyle, $parsedStructure] = $this->parseModelJSON($rawModelOutput, $includeWatermark);
		} catch (\JsonException) {
			throw new RuntimeException('LLM generated faulty JSON data');
		}

		$emptyPresentation = $this->getPresentationTemplate($presentationStyle);

		try {
			return $this->remoteService->transformDocumentStructure(
				'presentation.' . $format,
				$emptyPresentation,
				$parsedStructure,
				$format
			);
		} catch (\Exception) {
			throw new RuntimeException('Unable to apply transformations to presentation file');
		}
	}

	/**
	 * Finds the first balanced [ ] span that decodes to a list with at
	 * least one object entry. Bracket matching is string-aware so bullet
	 * arrays and quoted brackets inside the slides do not end the span
	 * early, and noise like "[10]" in surrounding prose is skipped because
	 * it carries no object entries.
	 */
	private function extractArraySpan(string $input): ?array {
		$length = strlen($input);
		$start = strpos($input, '[');
		while ($start !== false) {
			$depth = 0;
			$inString = false;
			$escaped = false;
			for ($i = $start; $i < $length; $i++) {
				$ch = $input[$i];
				if ($inString) {
					if ($escaped) {
						$escaped = false;
					} elseif ($ch === '\\') {
						$escaped = true;
					} elseif ($ch === '"') {
						$inString = false;
					}
					continue;
				}
				if ($ch === '"') {
					$inString = true;
				} elseif ($ch === '[' || $ch === '{') {
					$depth++;
				} elseif ($ch === ']' || $ch === '}') {
					$depth--;
					if ($depth === 0) {
						try {
							$decoded = json_decode(substr($input, $start, $i - $start + 1), associative: true, flags: JSON_THROW_ON_ERROR);
						} catch (\JsonException) {
							break;
						}
						if (is_array($decoded) && array_filter($decoded, 'is_array') !== []) {
							return $decoded;
						}
						break;
					}
				}
			}
			$start = strpos($input, '[', $start + 1);
		}
		return null;
	}

	/**
	 * Parses the JSON output from the LLM into
	 * JSON that Collabora expects
	 */
	private function parseModelJSON(string $jsonString, bool $includeWatermark = true): array {
		// Well-behaved output is pure JSON: a bare array of slides, an object
		// keyed by slide number, or a {"slides": [...]} wrapper. Chatty output
		// (markdown fences, surrounding prose) needs the array carved out.
		$modelJSON = null;
		try {
			$decoded = json_decode($jsonString, associative: true, flags: JSON_THROW_ON_ERROR);
			if (is_array($decoded)) {
				if (is_array($decoded['slides'] ?? null)) {
					$modelJSON = $decoded['slides'];
				} elseif (array_is_list($decoded)
					|| array_filter($decoded, fn ($v, $k) => (is_int($k) || (is_string($k) && ctype_digit($k))) && is_array($v) && !array_is_list($v) && array_key_exists('layout', $v), ARRAY_FILTER_USE_BOTH) !== []) {
					// Bare list, or object keyed by slide number — possibly
					// with named metadata fields alongside, which the slide
					// loop skips on its own. Only a slide-shaped entry —
					// one carrying a layout — at a numeric key qualifies,
					// integer or digit-only string (PHP keeps zero-padded
					// numbers as strings). Metadata next to a wrapper key
					// must not qualify, or the wrapped list would never be
					// carved out. A wrapper under any other key holds a list
					// instead and the scan below carves it out.
					$modelJSON = $decoded;
				}
			}
		} catch (\JsonException) {
		}

		if ($modelJSON === null) {
			$modelJSON = $this->extractArraySpan($jsonString);
		}
		if ($modelJSON === null && is_array($decoded ?? null)
			&& array_filter($decoded, fn ($v) => is_array($v) && !array_is_list($v) && array_key_exists('layout', $v)) !== []) {
			// no array to carve out, but the object carries a renderable slide
			// at a named key — models sometimes label slides instead of
			// numbering them; the loop skips whatever is not slide-shaped
			$modelJSON = $decoded;
		}
		if ($modelJSON === null) {
			throw new \JsonException('No JSON array of slide objects found in model output');
		}

		$layoutTypes = array_column(LayoutType::cases(), 'value');
		$presentation = new Presentation();

		// Positions index template slides: 0 is the cover (title layout),
		// 1+ are content slides. Only a slide added to the deck advances it.
		$position = 0;
		foreach ($modelJSON as $slideJSON) {
			if (!is_array($slideJSON)) {
				continue;
			}

			$style = is_string($slideJSON['presentationStyle'] ?? null)
				? strtolower(trim($slideJSON['presentationStyle']))
				: '';
			if (in_array($style, ['security', 'pitch', 'triangle'], true)) {
				$presentation->setStyle($style);
			}

			$layoutIndex = $slideJSON['layout'] ?? null;
			$validLayout = (is_int($layoutIndex) || is_string($layoutIndex))
				&& array_key_exists($layoutIndex, $layoutTypes);

			if (!$validLayout) {
				continue;
			}

			$slideLayout = LayoutType::from($layoutTypes[$layoutIndex]);

			$title = is_string($slideJSON['title'] ?? null) ? $slideJSON['title'] : '';
			$subtitle = is_string($slideJSON['subtitle'] ?? null) ? $slideJSON['subtitle'] : '';

			$content = $slideJSON['content'] ?? null;
			if (is_array($content)) {
				$content = array_values(array_filter(array_map(
					fn ($item) => is_string($item) ? $item : (is_scalar($item) ? (string)$item : null),
					$content
				), fn ($item) => $item !== null && $item !== ''));
			}

			if ($slideLayout === LayoutType::Title && $subtitle === '' && is_string($content)) {
				$subtitle = $content;
			}

			// One fallback for every unusable content — missing, wrong type,
			// empty string or empty array — on title and content slides alike.
			if ((!is_string($content) && !is_array($content))
				|| (is_string($content) && $content === '')
				|| (is_array($content) && $content === [])) {
				$content = $subtitle;
			}

			// A title slide edits the cover in place; a later one would
			// overwrite the current slide, so render it as a section slide.
			if ($slideLayout === LayoutType::Title && $position > 0) {
				$slideLayout = LayoutType::TitleContent;
			}
			// The cover slot is reserved for a title slide; a content slide
			// at index 0 would write its body into the cover's subtitle box.
			// If the first accepted slide is a content slide, clear the
			// cover so stock template text is not left visible.
			if ($slideLayout === LayoutType::TitleContent && $position === 0) {
				$presentation->addSlide(new TitleSlide(0, '', ''));
				$position = 1;
			}

			$slide = match ($slideLayout) {
				LayoutType::Title => new TitleSlide($position, $title, $subtitle),

				LayoutType::TitleContent => new TitleContentSlide($position, $title, $content),

				default => null,
			};

			if (is_null($slide)) {
				continue;
			}

			$presentation->addSlide($slide);
			$position++;
		}

		// Every entry skipped: fail the task so the provider's retry gets a
		// second attempt instead of shipping template placeholder text.
		if ($position === 0) {
			throw new \JsonException('No usable slide in model output');
		}

		if ($includeWatermark) {
			// Add a final slide with a note that this was generated by AI
			$this->addAiComment($position, $presentation);
		}

		return [$presentation->getStyle(), $presentation->getSlideCommands()];
	}

	private function addAiComment(int $index, Presentation $presentation) : void {
		$slide = new TitleContentSlide($index, '', $this->l10n->t('Generated using Artificial Intelligence'));
		$presentation->addSlide($slide);
	}

	/**
	 * Creates a presentation file in memory
	 *
	 * @return resource
	 */
	private function getPresentationTemplate(string $name = '') {
		$emptyPresentationContent = $this->templateManager->getAITemplate($name);
		$memoryStream = fopen('php://memory', 'r+');

		if (!$memoryStream) {
			throw new RuntimeException('Unable to open file stream');
		}

		fwrite($memoryStream, $emptyPresentationContent);
		rewind($memoryStream);

		return $memoryStream;
	}

	private function runLLMQuery(?string $userId, string $presentationText) {
		$prompt = self::PROMPT;
		$task = new Task(
			TextToText::ID,
			['input' => $prompt . "\n\n" . $presentationText],
			Application::APPNAME,
			$userId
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
}

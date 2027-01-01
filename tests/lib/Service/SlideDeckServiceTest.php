<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments;

use OCA\Richdocuments\Service\RemoteService;
use OCA\Richdocuments\Service\SlideDeckService;
use OCA\Richdocuments\TemplateManager;
use OCP\IConfig;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class SlideDeckServiceTest extends TestCase {
	private SlideDeckService $service;
	private ReflectionMethod $parseModelJSON;

	public function setUp(): void {
		parent::setUp();
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->service = new SlideDeckService(
			$this->createMock(IManager::class),
			$this->createMock(TemplateManager::class),
			$this->createMock(RemoteService::class),
			$this->createMock(IConfig::class),
			$l10n,
		);
		$this->parseModelJSON = new ReflectionMethod(SlideDeckService::class, 'parseModelJSON');
	}

	private function parse(string $json): array {
		return $this->parseModelJSON->invoke($this->service, $json, false);
	}

	public function testParsesValidModelOutput(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'My talk', 'subtitle' => 'An overview'],
			['layout' => 1, 'title' => 'Agenda', 'content' => ['One', 'Two']],
			['presentationStyle' => 'pitch'],
		]);

		[$style, $commands] = $this->parse($json);

		$this->assertSame('pitch', $style);
		$this->assertArrayHasKey('SlideCommands', $commands);
	}

	public function testSlideMissingContentFallsBackToSubtitle(): void {
		// Some smaller models emit "subtitle" instead of "content" on
		// title+content slides; that used to raise a TypeError.
		$json = json_encode([
			['layout' => 0, 'title' => 'My talk', 'subtitle' => 'An overview'],
			['layout' => 1, 'title' => 'Intro', 'subtitle' => 'What this is about'],
		]);

		[$style, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('What this is about', $inserts);
	}

	public function testSlideWithMissingFieldsDoesNotCrash(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'Only a title'],
			['layout' => 1],
			['layout' => 1, 'title' => 'Points', 'content' => ['A', 'B', 'C', 'D']],
		]);

		[$style, $commands] = $this->parse($json);

		$this->assertSame('security', $style);
		$this->assertNotEmpty($commands['SlideCommands']);
	}

	public function testSkipsEntriesWithoutValidLayout(): void {
		$json = json_encode([
			'just a string',
			['title' => 'No layout at all'],
			['layout' => 42, 'title' => 'Unknown layout'],
			['layout' => 0, 'title' => 'Title', 'subtitle' => 'Sub'],
		]);

		[$style, $commands] = $this->parse($json);

		// Only the last entry is a valid slide: 2 text inserts
		$this->assertCount(2, $commands['SlideCommands']);
	}

	public function testSkippedEntriesDoNotLeaveGapsInSlidePositions(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'Title', 'subtitle' => 'Sub'],
			'stray entry the model inserted',
			['layout' => 1, 'title' => 'Agenda', 'content' => 'Items'],
		]);

		[, $commands] = $this->parse($json);

		// The content slide renders at position 1 — a gap would make it
		// duplicate the wrong template slide and leave the body slide blank.
		$this->assertContains(['JumpToSlide' => 1], $commands['SlideCommands']);
		foreach ($commands['SlideCommands'] as $command) {
			$this->assertArrayNotHasKey('DuplicateSlide', $command);
		}
	}

	public function testContentSlideWithoutCoverStartsAtPositionOne(): void {
		// Index 0 of the bundled templates is always the cover; a content
		// slide there would write its body into the cover's subtitle box.
		// We also clear the cover so stock template text is not left visible.
		$json = json_encode([
			['layout' => 1, 'title' => 'Agenda', 'content' => ['A', 'B', 'C', 'D']],
		]);

		[, $commands] = $this->parse($json);

		$this->assertContains(['JumpToSlide' => 1], $commands['SlideCommands']);
		foreach ($commands['SlideCommands'] as $command) {
			$this->assertArrayNotHasKey('DuplicateSlide', $command);
		}
		// Clearing the cover adds two InsertText commands before the first
		// content jump; the slide order is cover clear, content slide.
		$this->assertCount(5, $commands['SlideCommands']);
	}

	public function testMidDeckTitleSlideWithContentArrayBecomesSectionSlide(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'Cover', 'subtitle' => 'Sub'],
			['layout' => 1, 'title' => 'Part one', 'content' => 'Text'],
			['layout' => 0, 'title' => 'Part two', 'content' => ['A', 'B']],
		]);

		[, $commands] = $this->parse($json);

		$this->assertContains(['JumpToSlide' => 2], $commands['SlideCommands']);
		$this->assertContains(['DuplicateSlide' => 1], $commands['SlideCommands']);
		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Part two', $inserts);
		$this->assertContains("• A\n• B", $inserts);
	}

	public function testMidDeckTitleSlideBecomesSectionSlide(): void {
		// TitleSlide commands have no JumpToSlide and edit the current slide:
		// a layout-0 entry after the cover would overwrite the previous
		// content slide, so it renders as a section slide instead.
		$json = json_encode([
			['layout' => 0, 'title' => 'Cover', 'subtitle' => 'Sub'],
			['layout' => 1, 'title' => 'Part one', 'content' => 'Text'],
			['layout' => 0, 'title' => 'Part two', 'subtitle' => 'Details'],
		]);

		[, $commands] = $this->parse($json);

		$this->assertContains(['JumpToSlide' => 2], $commands['SlideCommands']);
		$this->assertContains(['DuplicateSlide' => 1], $commands['SlideCommands']);
		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Part two', $inserts);
		$this->assertContains('Details', $inserts);
	}

	public function testInvalidContentFallsBackToSubtitle(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['layout' => 1, 'title' => 'X', 'content' => true, 'subtitle' => 'Recovered'],
		]);

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Recovered', $inserts);
	}

	public function testEmptyContentArrayFallsBackToSubtitle(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['layout' => 1, 'title' => 'X', 'content' => [['nested'], null, false], 'subtitle' => 'Fallback'],
		]);

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Fallback', $inserts);
	}

	public function testZeroBulletIsPreservedAfterNormalization(): void {
		// array_filter() default drops falsy values such as 0; the explicit
		// callback must keep a numeric 0 bullet.
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['layout' => 1, 'title' => 'X', 'content' => ['before', 0, 'after']],
		]);

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains("• before\n• 0\n• after", $inserts);
	}

	public function testContentArrayItemsAreNormalizedToStrings(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['layout' => 1, 'title' => 'X', 'content' => ['alpha', 123, ['nested'], 'beta']],
		]);

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains("• alpha\n• 123\n• beta", $inserts);
	}

	public function testTitleSlideUsesContentAsSubtitleFallback(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'content' => 'Sub from content'],
		]);

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Sub from content', $inserts);
	}

	public function testMarkdownFencesAreStripped(): void {
		$json = "```json\n" . json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
		]) . "\n```";

		[$style, $commands] = $this->parse($json);
		$this->assertCount(2, $commands['SlideCommands']);
	}

	public function testWatermarkAddsAiNoteSlideAtTheNextPosition(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['layout' => 1, 'title' => 'Agenda', 'content' => 'Items'],
		]);

		[, $commands] = $this->parseModelJSON->invoke($this->service, $json, true);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Generated using Artificial Intelligence', $inserts);
		$this->assertContains(['JumpToSlide' => 2], $commands['SlideCommands']);
	}

	public function testEmptyContentStringFallsBackToSubtitle(): void {
		// A content slide with an empty content string gets the same subtitle
		// recovery a demoted title slide already had.
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['layout' => 1, 'title' => 'X', 'content' => '', 'subtitle' => 'Recovered'],
		]);

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Recovered', $inserts);
	}

	public function testJsonExtractionCoversWrapperAndSurroundingText(): void {
		$inner = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
		]);
		// Chatter around the output plus a {"slides": [...]} wrapper: the
		// bracket span still yields the bare array.
		$wrapped = 'Sure, here is the deck: {"slides": ' . $inner . '} — hope this helps!';

		[, $commands] = $this->parse($wrapped);

		$this->assertCount(2, $commands['SlideCommands']);
	}

	public function testWrapperObjectWithMetadataArraysUnwrapsSlides(): void {
		// A {"slides": [...], "sources": [...]} wrapper: the sources array
		// must not bleed into the extracted slide list.
		$json = '{"slides":[{"layout":0,"title":"Roadmap","subtitle":"S"}],"sources":["Planning notes"]}';

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Roadmap', $inserts);
	}

	public function testMixedKeyMapWithNamedCoverIsNotDiscarded(): void {
		// No array anywhere, but a renderable slide at a named key: the object
		// is still a deck. The numbered entry without a layout is skipped.
		$json = '{"cover":{"layout":0,"title":"Roadmap","subtitle":"S"},"01":{"title":"Milestones"}}';

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Roadmap', $inserts);
		$this->assertNotContains('Milestones', $inserts);
	}

	public function testBracketedProseBeforeArrayIsIgnored(): void {
		$inner = json_encode([['layout' => 0, 'title' => 'T', 'subtitle' => 'S']]);
		// [draft] is not valid JSON, the scan moves past it; [10] is valid
		// JSON but carries no object entries, so it cannot win either.
		$wrapped = 'Notes [draft], score [10] — here is the deck: ' . $inner;

		[, $commands] = $this->parse($wrapped);

		$this->assertCount(2, $commands['SlideCommands']);
	}

	public function testBracketsInsideStringsDoNotEndTheSpan(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['layout' => 1, 'title' => 'X', 'content' => 'See [1] and ]broken[ refs'],
		]);

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('See [1] and ]broken[ refs', $inserts);
	}

	public function testObjectKeyedBySlideNumberStillParses(): void {
		// Legacy tolerance: some models index slides by position instead of
		// returning a bare array.
		$json = '{"0":{"layout":0,"title":"Cover","subtitle":"S"},"1":{"layout":1,"title":"Body","content":"X"}}';

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Cover', $inserts);
	}

	public function testWrapperUnderAlternateKeyFallsBackToExtraction(): void {
		// A {"deck": [...]} wrapper is not a recognized shape, but the scan
		// still carves the slide array out of it.
		$json = '{"deck":[{"layout":0,"title":"Roadmap","subtitle":"2027"}]}';

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Roadmap', $inserts);
	}

	public function testWrapperWithObjectMetadataStillCarvesSlidesOut(): void {
		// A {"deck": [...], "metadata": {...}} wrapper: the object-valued
		// metadata must not pass the whole wrapper off as a slide map, or the
		// wrapped slides would be skipped and the deck rejected.
		$json = '{"deck":[{"layout":0,"title":"Roadmap","subtitle":"2027"}],"metadata":{"topic":"planning"}}';

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Roadmap', $inserts);
	}

	public function testWrapperAlongsideZeroPaddedMetadataCarvesSlidesOut(): void {
		// A {"deck": [...], "01": {...}} shape: the object under the
		// zero-padded key is metadata without a layout, so it must not pass
		// the wrapper off as a slide map either.
		$json = '{"deck":[{"layout":0,"title":"Roadmap","subtitle":"2027"}],"01":{"topic":"planning"}}';

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Roadmap', $inserts);
	}

	public function testSlideMapWithZeroPaddedNumbersStillParses(): void {
		// Models sometimes number slides "01", "02": PHP keeps those keys as
		// strings, but the entries are still a numbered slide map.
		$json = '{"01":{"layout":0,"title":"Roadmap","subtitle":"2027"},"02":{"layout":1,"title":"Milestones","content":"Launch in May"}}';

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Roadmap', $inserts);
		$this->assertContains('Launch in May', $inserts);
	}

	public function testSlideMapWithNamedMetadataFieldStillParses(): void {
		// A position-keyed slide map carrying a top-level named field: the
		// entries are still slides, the metadata is skipped in the loop.
		$json = '{"0":{"layout":0,"title":"Roadmap","subtitle":"2027"},"1":{"layout":1,"title":"Milestones","content":"Launch in May"},"presentationStyle":"pitch"}';

		[, $commands] = $this->parse($json);

		$inserts = array_column(
			array_merge(...array_map('array_values', $commands['SlideCommands'])),
			'InsertText'
		);
		$this->assertContains('Roadmap', $inserts);
		$this->assertContains('Launch in May', $inserts);
	}

	public function testNonArrayOutputThrowsJsonException(): void {
		$this->expectException(\JsonException::class);
		$this->parse('"just a string"');
	}

	public function testNullOutputThrowsJsonException(): void {
		$this->expectException(\JsonException::class);
		$this->parse('null');
	}

	public function testValidPresentationStyleIsApplied(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['presentationStyle' => 'triangle'],
		]);

		[$style] = $this->parse($json);
		$this->assertSame('triangle', $style);
	}

	public function testPresentationStyleValueIsNormalized(): void {
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['presentationStyle' => ' Pitch '],
		]);

		[$style] = $this->parse($json);
		$this->assertSame('pitch', $style);
	}

	public function testStyleAndLayoutOnSameEntryProcessesSlide(): void {
		// A single object may legitimately carry both a theme and a slide;
		// setting the style must not discard the slide.
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S', 'presentationStyle' => ' Pitch '],
		]);

		[$style, $commands] = $this->parse($json);

		$this->assertSame('pitch', $style);
		$this->assertCount(2, $commands['SlideCommands']);
	}

	public function testStyleOnlyEntryWithoutAnyUsableSlideThrows(): void {
		// Without a single usable slide the task must fail, so the provider's
		// retry gets a second attempt instead of shipping template placeholders.
		$this->expectException(\JsonException::class);
		$this->parse(json_encode([['presentationStyle' => 'triangle']]));
	}

	public function testEmptyOrUnknownPresentationStyleKeepsDefault(): void {
		// The prompt example ends with `{ "presentationStyle": "" }` — models
		// may echo it back. An empty style yields an empty template file.
		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['presentationStyle' => ''],
		]);

		[$style] = $this->parse($json);
		$this->assertSame('security', $style);

		$json = json_encode([
			['layout' => 0, 'title' => 'T', 'subtitle' => 'S'],
			['presentationStyle' => 'neon'],
		]);

		[$style] = $this->parse($json);
		$this->assertSame('security', $style);
	}
}

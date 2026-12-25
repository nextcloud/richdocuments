<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\DirectEditing;

use OCA\Richdocuments\DirectEditing\CreateDocument;
use OCA\Richdocuments\TemplateManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

class CreateDocumentTest extends TestCase {
	public function testTemplatesAreKeyedById(): void {
		$templateManager = $this->createMock(TemplateManager::class);
		$templateManager->method('getAllFormatted')
			->with('document')
			->willReturn([
				['id' => 12, 'name' => 'Empty'],
				['id' => 34, 'name' => 'Letter.odt', 'preview' => 'https://example.com/preview/34'],
			]);
		$creator = new CreateDocument(
			$this->createMock(IL10N::class),
			$this->createMock(IConfig::class),
			$this->createMock(IURLGenerator::class),
			$templateManager,
			$this->createMock(IEventDispatcher::class),
		);

		$templates = $creator->getTemplates();

		$this->assertSame([12, 34], array_keys($templates));
		$this->assertSame(
			['id' => '34', 'title' => 'Letter.odt', 'preview' => 'https://example.com/preview/34'],
			$templates[34]->jsonSerialize(),
		);
		$this->assertStringStartsWith('{', json_encode($templates));
	}
}

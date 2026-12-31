<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Service;

use OCA\Richdocuments\Service\FontService;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FontServiceTest extends TestCase {
	private ISimpleFolder&MockObject $fontDir;
	private ISimpleFolder&MockObject $overviewDir;
	private ICache&MockObject $cache;
	private FontService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->fontDir = $this->createMock(ISimpleFolder::class);
		$this->overviewDir = $this->createMock(ISimpleFolder::class);
		$this->cache = $this->createMock(ICache::class);

		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturnMap([
			['fonts', $this->fontDir],
			['font-overviews', $this->overviewDir],
		]);

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->cache);

		$this->service = new FontService(
			$appData,
			$cacheFactory,
			$this->createStub(IURLGenerator::class),
			$this->createStub(IConfig::class),
		);
	}

	#[Test]
	public function deleteFontFileDeletesFontAndOverview(): void {
		$font = $this->createMock(ISimpleFile::class);
		$font->expects($this->once())->method('delete');
		$this->fontDir->method('fileExists')->with('Font.ttf')->willReturn(true);
		$this->fontDir->method('getFile')->with('Font.ttf')->willReturn($font);

		$overview = $this->createMock(ISimpleFile::class);
		$overview->expects($this->once())->method('delete');
		$this->overviewDir->method('fileExists')->with('Font.ttf.png')->willReturn(true);
		$this->overviewDir->method('getFile')->with('Font.ttf.png')->willReturn($overview);

		$this->cache->expects($this->once())->method('remove')->with('fontFileNames');

		$this->assertTrue($this->service->deleteFontFile('Font.ttf'));
	}

	#[Test]
	public function deleteFontFileCleansUpOverviewWhenFontIsMissing(): void {
		$this->fontDir->method('fileExists')->with('Font.ttf')->willReturn(false);
		$this->fontDir->expects($this->never())->method('getFile');

		$overview = $this->createMock(ISimpleFile::class);
		$overview->expects($this->once())->method('delete');
		$this->overviewDir->method('fileExists')->with('Font.ttf.png')->willReturn(true);
		$this->overviewDir->method('getFile')->with('Font.ttf.png')->willReturn($overview);

		$this->cache->expects($this->once())->method('remove')->with('fontFileNames');

		$this->assertFalse($this->service->deleteFontFile('Font.ttf'));
	}
}

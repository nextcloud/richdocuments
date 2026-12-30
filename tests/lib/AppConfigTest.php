<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments;

use OCA\Richdocuments\AppConfig;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\GlobalScale\IConfig as IGlobalScaleConfig;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class AppConfigTest extends TestCase {
	/** @var IConfig|MockObject */
	private $config;
	/** @var IAppConfig */
	private $appConfig;

	public function setUp(): void {
		parent::setUp();
		$this->config = $this->createMock(IConfig::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->gsConfig = $this->createMock(IGlobalScaleConfig::class);

		$this->appConfig = new AppConfig($this->config, $this->appConfig, $this->appManager, $this->gsConfig);
	}

	public function testGetAppValueArrayWithValues(): void {
		$this->config->expects($this->once())
			->method('getAppValue')
			->with('files', 'watermark_allGroupsList', '')
			->willReturn('1,2,3');

		$result = $this->appConfig->getAppValueArray('watermark_allGroupsList');

		$this->assertSame(['1', '2', '3'], $result);
	}

	public function testGetAppValueArrayWithSingleValue(): void {
		$this->config->expects($this->once())
			->method('getAppValue')
			->with('files', 'watermark_allTagsList', '')
			->willReturn('1');

		$result = $this->appConfig->getAppValueArray('watermark_allTagsList');

		$this->assertSame(['1'], $result);
	}

	public function testGetAppValueArrayWithNoneValue(): void {
		$this->config->expects($this->once())
			->method('getAppValue')
			->with('files', 'watermark_allTagsList', '')
			->willReturn('');

		$result = $this->appConfig->getAppValueArray('watermark_allTagsList');

		$this->assertSame([], $result);
	}

	public function testGetAppValueArrayWithUnsetKey(): void {
		$this->config->expects($this->once())
			->method('getAppValue')
			->willReturnCallback(fn ($app, $key, $default) => $default);

		$result = $this->appConfig->getAppValueArray('watermark_allTagsList');

		$this->assertSame([], $result);
	}

	public function testGetAppSettingsKeepsTagIdsAsStrings(): void {
		$this->config->method('getAppKeys')
			->willReturnMap([
				['richdocuments', []],
				['files', ['watermark_allTagsList']],
			]);
		$this->config->method('getAppValue')
			->with('files', 'watermark_allTagsList', '')
			->willReturn('7389182736451829761,12');

		$result = $this->appConfig->getAppSettings();

		$this->assertSame(['7389182736451829761', '12'], $result['watermark_allTagsList']);
	}

	public function testGetPreviewConversionTimeoutReturnsDefault(): void {
		$this->config->expects($this->once())
			->method('getAppValue')
			->with('richdocuments', 'preview_conversion_timeout', 5)
			->willReturn(5);

		$this->assertSame(5, $this->appConfig->getPreviewConversionTimeout());
	}

	public function testGetPreviewConversionTimeoutReturnsConfiguredValue(): void {
		$this->config->expects($this->once())
			->method('getAppValue')
			->with('richdocuments', 'preview_conversion_timeout', 5)
			->willReturn(30);

		$this->assertSame(30, $this->appConfig->getPreviewConversionTimeout());
	}

	public function testGetPreviewConversionMaxFileSizeReturnsDefault(): void {
		$this->config->expects($this->once())
			->method('getAppValue')
			->with('richdocuments', 'preview_conversion_max_filesize', 104857600)
			->willReturn(104857600);

		$this->assertSame(104857600, $this->appConfig->getPreviewConversionMaxFileSize());
	}

	public function testGetPreviewConversionMaxFileSizeReturnsConfiguredValue(): void {
		$this->config->expects($this->once())
			->method('getAppValue')
			->with('richdocuments', 'preview_conversion_max_filesize', 104857600)
			->willReturn(52428800);

		$this->assertSame(52428800, $this->appConfig->getPreviewConversionMaxFileSize());
	}

	public static function remoteLinksOriginsProvider(): array {
		return [
			'empty' => ['', []],
			'comma and space separated' => [
				'https://a.example, https://b.example https://c.example',
				['https://a.example', 'https://b.example', 'https://c.example'],
			],
			'path dropped, port kept' => ['https://a.example:9980/browser/cool.html', ['https://a.example:9980']],
			'scheme and host lowercased' => ['HTTPS://A.Example', ['https://a.example']],
			'other scheme or no host dropped' => ['ftp://a.example,https://,a.example,http://b.example', ['http://b.example']],
			'duplicates removed' => ['https://a.example,https://A.example/path', ['https://a.example']],
		];
	}

	#[DataProvider('remoteLinksOriginsProvider')]
	public function testGetRemoteLinksOrigins(string $value, array $expected): void {
		$this->config->method('getAppValue')
			->with('richdocuments', 'remote_links_origins', '')
			->willReturn($value);

		$this->assertSame($expected, $this->appConfig->getRemoteLinksOrigins());
	}
}

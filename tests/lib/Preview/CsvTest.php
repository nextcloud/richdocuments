<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Preview;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Capabilities;
use OCA\Richdocuments\Preview\Csv;
use OCA\Richdocuments\Service\RemoteService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CsvTest extends TestCase {
	public function testGetMimeType(): void {
		$capabilities = $this->createMock(Capabilities::class);
		$capabilities->method('getCapabilities')->willReturn(['richdocuments' => []]);

		$provider = new Csv(
			$this->createMock(RemoteService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(AppConfig::class),
			$capabilities,
		);

		$this->assertSame(Csv::MIMETYPE_REGEX, $provider->getMimeType());
	}

	public function testMimeTypeRegexMatchesCsv(): void {
		$this->assertMatchesRegularExpression(Csv::MIMETYPE_REGEX, 'text/csv');
		$this->assertDoesNotMatchRegularExpression(Csv::MIMETYPE_REGEX, 'text/plain');
	}
}

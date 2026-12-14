<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Command;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Command\ActivateConfig;
use OCA\Richdocuments\Service\AuditService;
use OCA\Richdocuments\Service\CapabilitiesService;
use OCA\Richdocuments\Service\ConnectivityService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class ActivateConfigTest extends TestCase {
	private AppConfig $appConfig;
	private ConnectivityService $connectivityService;
	private AuditService $auditService;
	private CommandTester $commandTester;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(AppConfig::class);
		$this->connectivityService = $this->createMock(ConnectivityService::class);
		$this->auditService = $this->createMock(AuditService::class);

		$this->commandTester = new CommandTester(new ActivateConfig(
			$this->appConfig,
			$this->connectivityService,
			$this->createMock(CapabilitiesService::class),
			$this->auditService,
		));
	}

	/**
	 * The callback url is written on every run, either to the given value or back to the autodetect
	 * default, so it is always part of the audited change.
	 */
	public function testAuditsTheWrittenKeys(): void {
		$this->expectAuditLog('wopi_url, wopi_callback_url');

		$this->assertSame(0, $this->commandTester->execute(['--wopi-url' => 'https://collabora.example']));
	}

	public function testAuditsTheCallbackUrlResetWithoutOptions(): void {
		$this->expectAuditLog('wopi_callback_url');

		$this->assertSame(0, $this->commandTester->execute([]));
	}

	/**
	 * The values are written before connectivity is tested and are not rolled back when that test
	 * fails, so the configuration really did change.
	 */
	public function testAuditsEvenWhenConnectivityFails(): void {
		$this->connectivityService->method('testDiscovery')
			->willThrowException(new \RuntimeException('Collabora is down'));
		$this->expectAuditLog('wopi_url, wopi_callback_url');

		$this->assertSame(1, $this->commandTester->execute(['--wopi-url' => 'https://collabora.example']));
	}

	private function expectAuditLog(string $keys): void {
		$this->auditService->expects($this->once())
			->method('log')
			->with(
				'richdocuments.admin_settings.cli_updated',
				'Collabora admin settings were updated from the command line: changed keys "%s"',
				['keys' => $keys],
			);
	}
}

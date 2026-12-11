<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Middleware;

use OCA\Richdocuments\Controller\WopiController;
use OCA\Richdocuments\Db\WopiMapper;
use OCA\Richdocuments\Exceptions\WopiException;
use OCA\Richdocuments\Service\DiscoveryService;
use OCA\Richdocuments\Service\ProofKeyService;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

final class WOPIMiddlewareTest extends \PHPUnit\Framework\TestCase {
	/**
	 * @var IConfig|(IConfig&\PHPUnit\Framework\MockObject\MockObject)|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $config;
	/**
	 * @var IRequest|(IRequest&\PHPUnit\Framework\MockObject\MockObject)|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $request;
	/**
	 * @var WopiMapper|(WopiMapper&\PHPUnit\Framework\MockObject\MockObject)|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $wopiMapper;
	/**
	 * @var \PHPUnit\Framework\MockObject\MockObject|LoggerInterface|(LoggerInterface&\PHPUnit\Framework\MockObject\MockObject)
	 */
	private $logger;
	private $discoveryService;
	private $urlGenerator;
	private $proofKeyService;
	private WOPIMiddleware $middleware;

	public function setUp(): void {
		parent::setUp();
		$this->config = $this->createMock(IConfig::class);
		$this->request = $this->createMock(IRequest::class);
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->discoveryService = $this->createMock(DiscoveryService::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->proofKeyService = $this->createMock(ProofKeyService::class);

		$this->middleware = new WOPIMiddleware(
			$this->config,
			$this->urlGenerator,
			$this->request,
			$this->discoveryService,
			$this->wopiMapper,
			$this->logger,
			$this->proofKeyService,
		);
	}

	/** @dataProvider dataAllow */
	public function testAllow(string $ip, string $allowList, bool $result): void {
		$this->request->expects($this->once())
			->method('getRemoteAddress')
			->willReturn($ip);
		$this->config->expects(self::any())
			->method('getAppValue')
			->willReturn($allowList);
		self::assertEquals($result, $this->middleware->isWOPIAllowed());
	}

	/** @dataProvider dataWopiServerAddress */
	public function testIsWopiServerAddress(string $ip, string $allowList, bool $result): void {
		$this->request->expects(self::any())
			->method('getRemoteAddress')
			->willReturn($ip);
		$this->config->expects(self::any())
			->method('getAppValue')
			->willReturn($allowList);
		self::assertEquals($result, $this->middleware->isWopiServerAddress());
	}

	public static function dataWopiServerAddress(): array {
		return [
			// An unconfigured allow list proves nothing about the origin
			['192.168.178.1', '', false],
			['192.168.178.1', '192.168.178.1', true],
			['192.168.178.1', '192.168.178.2', false],
			['192.168.178.230', '192.168.178.1/24', true],
			['192.168.179.1', '192.168.178.1/24', false],
			['2001:0DB8:8280:97e8:6c18:0000:a53f:0001', '2001:0DB8:8280::/48', true],
			['2001:0DB8:8180:97e8:6c18:0000:a53f:0001', '2001:0DB8:8280::/48', false],
		];
	}

	public function testIsTrustedWopiServerDefaultsToFalse(): void {
		self::assertFalse($this->middleware->isTrustedWopiServer());
	}

	/**
	 * Only the settings handlers are exempt from the proof validation.
	 */
	public function testProofIsValidatedForAUrlNamingTheSettingsPath(): void {
		$this->request->method('getRequestUri')->willReturn('/index.php/apps/richdocuments/wopi/files/1_oc/contents?access_token=token&x=/wopi/settings');
		$this->request->method('getParam')->willReturnMap([['access_token', null, 'token'], ['fileId', null, '1_oc']]);
		$this->request->method('getHeader')->willReturn('');
		$this->discoveryService->method('hasProofKey')->willReturn(true);
		$this->proofKeyService->method('isOldTimestamp')->willReturn(false);
		$this->proofKeyService->method('isProofValid')->willReturn(false);

		$this->expectException(WopiException::class);

		$this->middleware->beforeController($this->createMock(WopiController::class), 'getFile');
	}

	public function testSettingsEndpointsSkipTheFileBoundChecks(): void {
		$this->discoveryService->expects(self::never())->method('hasProofKey');

		$this->middleware->beforeController($this->createMock(WopiController::class), 'getSettings');

		self::assertFalse($this->middleware->isWOPIRequest());
	}

	public static function dataAllow(): array {
		return [
			['192.168.178.1', '192.168.178.1', true],
			['192.168.178.1', '192.168.178.2', false],
			['192.168.178.1', '192.168.178.1/24', true],
			['192.168.178.230', '192.168.178.1/24', true],
			['192.168.179.1', '192.168.178.1/24', false],
			['10.0.0.10', '10.0.0.0/8', true],
			['2001:0DB8:8280:97e8:6c18:0000:a53f:0001', '2001:0DB8:8280:97e8:6c18:0000:a53f:0001', true],
			['2001:0DB8:8280:97e8:6c18:0000:a53f:0001', '2001:0DB8:8280:97e8:6c18:0000:a53f:0001/128', true],
			['2001:0DB8:8280:97e8:6c18:0000:a53f:0001', '2001:0DB8:8280::/48', true],
			['2001:0DB8:8180:97e8:6c18:0000:a53f:0001', '2001:0DB8:8280::/48', false],
			['2001:0DB8:8180:97e8:6c18:0000:a53f:0001', '2001:0DB8::/32', true],
		];
	}
}

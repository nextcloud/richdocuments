<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Middleware;

use OCA\Richdocuments\Controller\WopiController;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Db\WopiMapper;
use OCA\Richdocuments\Exceptions\WopiException;
use OCA\Richdocuments\Helper;
use OCA\Richdocuments\Service\DiscoveryService;
use OCA\Richdocuments\Service\ProofKeyService;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

class WOPIMiddlewareTest extends \PHPUnit\Framework\TestCase {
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
		$this->request->method('getParam')->willReturnMap([['access_token', '', 'token'], ['fileId', null, '1_oc']]);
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

	public static function dataAccessTokenSource(): array {
		return [
			'header only' => ['header-token', '', 'header-token'],
			// URLs with their own token, e.g. a federated TemplateSource, keep it
			'query wins over header' => ['header-token', 'query-token', 'query-token'],
			'query only' => ['', 'query-token', 'query-token'],
		];
	}

	/** @dataProvider dataAccessTokenSource */
	public function testAccessTokenIsReadFromQueryWithHeaderFallback(string $header, string $query, string $expected) {
		$this->request->method('getParam')->willReturnMap([['access_token', '', $query], ['fileId', null, '1_oc']]);
		$this->request->method('getHeader')->willReturnMap([
			[Helper::ACCESS_TOKEN_HEADER, $header],
			['X-WOPI-Proof', 'proof'],
			['X-WOPI-ProofOld', ''],
			['X-WOPI-TimeStamp', '0'],
		]);
		$this->request->method('getRequestUri')->willReturn('/index.php/apps/richdocuments/wopi/files/1_oc');
		$this->discoveryService->method('hasProofKey')->willReturn(true);
		$this->proofKeyService->method('isOldTimestamp')->willReturn(false);
		$this->proofKeyService->expects(self::once())->method('isProofValid')
			->with($expected, self::anything(), self::anything(), self::anything(), self::anything())
			->willReturn(true);
		$wopi = new Wopi();
		$wopi->setFileid(1);
		$this->wopiMapper->expects(self::once())->method('getWopiForToken')->with($expected)->willReturn($wopi);

		$this->middleware->beforeController($this->createMock(WopiController::class), 'getFile');

		self::assertTrue($this->middleware->isTrustedWopiServer());
	}
}

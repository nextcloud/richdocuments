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
use OCA\Richdocuments\Exceptions\UnknownTokenException;
use OCA\Richdocuments\Exceptions\WopiException;
use OCA\Richdocuments\Helper;
use OCA\Richdocuments\Service\DiscoveryService;
use OCA\Richdocuments\Service\ProofKeyService;
use OCP\Files\NotPermittedException;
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
	private $discoveryService;
	private $proofKeyService;
	private $wopiMapper;
	private WOPIMiddleware $middleware;

	public function setUp(): void {
		parent::setUp();
		$this->config = $this->createMock(IConfig::class);
		$this->request = $this->createMock(IRequest::class);
		$this->discoveryService = $this->createMock(DiscoveryService::class);
		$this->proofKeyService = $this->createMock(ProofKeyService::class);
		$this->wopiMapper = $this->createMock(WopiMapper::class);

		$this->middleware = new WOPIMiddleware(
			$this->config,
			$this->createStub(IURLGenerator::class),
			$this->request,
			$this->discoveryService,
			$this->wopiMapper,
			$this->createStub(LoggerInterface::class),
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

		$this->middleware->beforeController($this->createStub(WopiController::class), 'getFile');
	}

	public function testSettingsEndpointsSkipTheFileBoundChecks(): void {
		$this->discoveryService->expects(self::never())->method('hasProofKey');

		$this->middleware->beforeController($this->createStub(WopiController::class), 'getSettings');

		self::assertFalse($this->middleware->isWOPIRequest());
	}

	/**
	 * Runs the middleware for a request that addresses $fileId with the token "token",
	 * which belongs to file 1.
	 */
	private function validate(string $fileId, string $methodName = 'getFile'): void {
		$wopi = new Wopi();
		$wopi->setToken('token');
		$wopi->setFileid(1);
		$this->wopiMapper->method('getWopiForToken')->willReturn($wopi);
		$this->request->method('getParam')->willReturnMap([['access_token', '', 'token'], ['fileId', null, $fileId]]);
		$this->request->method('getHeader')->willReturn('');
		$this->config->method('getAppValue')->willReturn('');

		$this->middleware->beforeController($this->createMock(WopiController::class), $methodName);
	}

	public function testKeepsTheValidatedSessionForItsTokenOnly(): void {
		self::assertNull($this->middleware->getValidatedWopi('token'));

		$this->validate('1_oc');

		self::assertSame('token', $this->middleware->getValidatedWopi('token')?->getToken());
		self::assertNull($this->middleware->getValidatedWopi('other'));
		self::assertNull($this->middleware->getValidatedWopi(''));
	}

	public function testKeepsNoSessionForAnotherFile(): void {
		try {
			$this->validate('2_oc');
			self::fail('The token must not be accepted for another file');
		} catch (NotPermittedException) {
		}

		self::assertNull($this->middleware->getValidatedWopi('token'));
	}

	public function testARejectedRequestDropsTheSessionOfThePreviousOne(): void {
		$this->validate('1_oc');
		self::assertNotNull($this->middleware->getValidatedWopi('token'));

		$this->discoveryService->method('hasProofKey')->willThrowException(new UnknownTokenException());
		try {
			$this->middleware->beforeController($this->createMock(WopiController::class), 'getFile');
			self::fail('The request must not be accepted');
		} catch (NotPermittedException) {
		}

		self::assertNull($this->middleware->getValidatedWopi('token'));
	}

	public function testKeepsNoSessionForSettingsEndpoints(): void {
		$this->validate('1_oc', 'getSettings');

		self::assertNull($this->middleware->getValidatedWopi('token'));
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

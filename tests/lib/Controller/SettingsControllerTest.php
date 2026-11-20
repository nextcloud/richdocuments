<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Controller;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Capabilities;
use OCA\Richdocuments\Controller\SettingsController;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Db\WopiMapper;
use OCA\Richdocuments\PermissionManager;
use OCA\Richdocuments\Service\CapabilitiesService;
use OCA\Richdocuments\Service\ConnectivityService;
use OCA\Richdocuments\Service\DemoService;
use OCA\Richdocuments\Service\DiscoveryService;
use OCA\Richdocuments\Service\FontService;
use OCA\Richdocuments\Service\SettingsService;
use OCA\Richdocuments\TemplateManager;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\SystemTag\ISystemTagObjectMapper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SettingsControllerTest extends TestCase {
	private WopiMapper $wopiMapper;
	private IUserManager $userManager;
	private PermissionManager $permissionManager;
	private SettingsService $settingsService;

	protected function setUp(): void {
		parent::setUp();

		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->permissionManager = new PermissionManager(
			$this->createMock(AppConfig::class),
			$this->createMock(IConfig::class),
			$this->createMock(IGroupManager::class),
			$this->userManager,
			$this->createMock(IUserSession::class),
			$this->createMock(ISystemTagObjectMapper::class),
		);
		$this->settingsService = $this->createMock(SettingsService::class);
	}

	private function makeController(
		?AppConfig $appConfig = null,
		?DiscoveryService $discoveryService = null,
		?CapabilitiesService $capabilitiesService = null,
	): SettingsController {
		return new SettingsController(
			'richdocuments',
			$this->createMock(IRequest::class),
			$this->createMock(IL10N::class),
			$appConfig ?? $this->createMock(AppConfig::class),
			$this->createMock(IConfig::class),
			$this->createMock(ConnectivityService::class),
			$discoveryService ?? $this->createMock(DiscoveryService::class),
			$capabilitiesService ?? $this->createMock(CapabilitiesService::class),
			$this->createMock(DemoService::class),
			$this->createMock(FontService::class),
			$this->settingsService,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IURLGenerator::class),
			$this->wopiMapper,
			$this->permissionManager,
			'admin',
			$this->createMock(TemplateManager::class),
		);
	}

	private function givenSettingsToken(?string $editorUid, bool $userExists = true, ?string $ownerUid = null): void {
		$wopi = new Wopi();
		$wopi->setToken('token');
		$wopi->setTokenType(Wopi::TOKEN_TYPE_SETTING_AUTH);
		$wopi->setEditorUid($editorUid);
		$wopi->setOwnerUid($ownerUid ?? $editorUid ?? '');

		$this->wopiMapper->method('getWopiForToken')->willReturn($wopi);
		$this->userManager->method('userExists')->willReturn($userExists);
	}

	/**
	 * A public session holds a settings token with no user. An empty user would collapse
	 * "userconfig/" back onto the userconfig folder itself, so the category segment would address
	 * another user's directory and serve that user's file contents.
	 */
	public function testGetSettingsFileRefusesUserConfigForEmptyUser(): void {
		$this->givenSettingsToken('', userExists: false);
		$this->settingsService->expects($this->never())->method('getSettingsFile');

		$response = $this->makeController()->getSettingsFile(
			'userconfig',
			'token',
			'victim',
			'wordbook/victim-private.dic',
		);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testGetSettingsFileRefusesUserConfigForUnknownUser(): void {
		$this->givenSettingsToken('Guest-a1b2c3d4', userExists: false);
		$this->settingsService->expects($this->never())->method('getSettingsFile');

		$response = $this->makeController()->getSettingsFile('userconfig', 'token', 'wordbook', 'x.dic');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testGetSettingsFileRefusesUnknownType(): void {
		$this->givenSettingsToken('admin');
		$this->settingsService->expects($this->never())->method('getSettingsFile');

		$response = $this->makeController()->getSettingsFile('fonts', 'token', 'injected', 'evil.ttf');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testGetSettingsFileRefusesNonSettingsToken(): void {
		$wopi = new Wopi();
		$wopi->setToken('token');
		$wopi->setTokenType(Wopi::TOKEN_TYPE_USER);
		$wopi->setEditorUid('admin');
		$this->wopiMapper->method('getWopiForToken')->willReturn($wopi);
		$this->settingsService->expects($this->never())->method('getSettingsFile');

		$response = $this->makeController()->getSettingsFile('userconfig', 'token', 'wordbook', 'x.dic');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * The user directory comes from the token, so the path is always scoped to its owner.
	 */
	public function testGetSettingsFileScopesUserConfigToTheTokenOwner(): void {
		$this->givenSettingsToken('alice');

		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willReturn('content');
		$file->method('getMimeType')->willReturn('application/octet-stream');

		$this->settingsService->expects($this->once())
			->method('getSettingsFile')
			->with('userconfig/alice', 'wordbook', 'x.dic')
			->willReturn($file);

		$response = $this->makeController()->getSettingsFile('userconfig', 'token', 'wordbook', 'x.dic');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/**
	 * Shared settings are instance wide and carry no user, so a public session must still read them.
	 */
	public function testGetSettingsFileAllowsSystemConfigForEmptyUser(): void {
		$this->givenSettingsToken('', userExists: false);

		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willReturn('content');
		$file->method('getMimeType')->willReturn('application/octet-stream');

		$this->settingsService->expects($this->once())
			->method('getSettingsFile')
			->with('systemconfig', 'wordbook', 'shared.dic')
			->willReturn($file);

		$response = $this->makeController()->getSettingsFile('systemconfig', 'token', 'wordbook', 'shared.dic');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/**
	 * The owner of a settings token is not the session it was handed to, so the path must be built
	 * from the editor alone. Falling back to the owner would serve that user's settings to a
	 * session that has no editor of its own.
	 */
	public function testGetSettingsFileDoesNotFallBackToTheTokenOwner(): void {
		$this->givenSettingsToken('', userExists: false, ownerUid: 'alice');
		$this->settingsService->expects($this->never())->method('getSettingsFile');

		$response = $this->makeController()->getSettingsFile('userconfig', 'token', 'wordbook', 'x.dic');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * When both are set the editor still decides, so the owner cannot widen the path either.
	 */
	public function testGetSettingsFileScopesToTheEditorNotTheOwner(): void {
		$this->givenSettingsToken('alice', ownerUid: 'bob');

		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willReturn('content');
		$file->method('getMimeType')->willReturn('application/octet-stream');

		$this->settingsService->expects($this->once())
			->method('getSettingsFile')
			->with('userconfig/alice', 'wordbook', 'x.dic')
			->willReturn($file);

		$response = $this->makeController()->getSettingsFile('userconfig', 'token', 'wordbook', 'x.dic');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testSetupCodeKeepsCertificateVerification(): void {
		if (PHP_OS_FAMILY !== 'Linux' || !in_array(php_uname('m'), ['x86_64', 'aarch64'], true)) {
			$this->markTestSkipped('The built-in CODE server is only set up on Linux x86_64 and aarch64');
		}

		$appConfig = $this->createMock(AppConfig::class);
		$appConfig->method('getAppValue')->with('wopi_url')->willReturn('');
		$appConfig->expects($this->once())
			->method('setAppValue')
			->with('wopi_url', 'https://cloud.example/apps/richdocumentscode/proxy.php?req=');

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkTo')->willReturn('/apps/richdocumentscode/');
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(fn (string $url) => 'https://cloud.example' . $url);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(true);
		$capabilities = $this->createMock(Capabilities::class);
		$capabilities->method('getCapabilities')->willReturn(['richdocuments' => []]);

		$this->makeController(
			$appConfig,
			$this->createOfflineService(DiscoveryService::class),
			$this->createOfflineService(CapabilitiesService::class),
		)->setupCode($urlGenerator, $appManager, $capabilities);
	}

	/**
	 * fetch() is final, so a plain mock would run it without its constructor.
	 * Build the real service with mocked dependencies and let every request fail.
	 *
	 * @template T of object
	 * @param class-string<T> $class
	 * @return T
	 */
	private function createOfflineService(string $class): object {
		$arguments = [];
		foreach ((new \ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
			$argument = $this->createMock($parameter->getType()->getName());
			if ($argument instanceof IClientService) {
				$argument->method('newClient')->willThrowException(new \Exception('No network in unit tests'));
			}
			$arguments[] = $argument;
		}
		return $this->getMockBuilder($class)
			->setConstructorArgs($arguments)
			->onlyMethods(['resetCache'])
			->getMock();
	}
}

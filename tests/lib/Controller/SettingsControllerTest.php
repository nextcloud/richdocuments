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
use OCA\Richdocuments\Exceptions\ExpiredTokenException;
use OCA\Richdocuments\Exceptions\UnknownTokenException;
use OCA\Richdocuments\PermissionManager;
use OCA\Richdocuments\Service\AuditService;
use OCA\Richdocuments\Service\CapabilitiesService;
use OCA\Richdocuments\Service\ConnectivityService;
use OCA\Richdocuments\Service\DemoService;
use OCA\Richdocuments\Service\DiscoveryService;
use OCA\Richdocuments\Service\FontService;
use OCA\Richdocuments\Service\SettingsService;
use OCA\Richdocuments\TemplateManager;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\PreConditionNotMetException;
use OCP\SystemTag\ISystemTagObjectMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SettingsControllerTest extends TestCase {
	private WopiMapper $wopiMapper;
	private IUserManager $userManager;
	private PermissionManager $permissionManager;
	private SettingsService $settingsService;
	private ConnectivityService $connectivityService;
	private LoggerInterface $logger;
	private AuditService $auditService;
	private IConfig $config;
	private FontService $fontService;

	protected function setUp(): void {
		parent::setUp();

		$this->auditService = $this->createMock(AuditService::class);
		$this->config = $this->createMock(IConfig::class);
		$this->fontService = $this->createMock(FontService::class);
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->permissionManager = new PermissionManager(
			$this->createStub(AppConfig::class),
			$this->createStub(IConfig::class),
			$this->createStub(IGroupManager::class),
			$this->userManager,
			$this->createStub(IUserSession::class),
			$this->createStub(ISystemTagObjectMapper::class),
		);
		$this->settingsService = $this->createMock(SettingsService::class);
		$this->connectivityService = $this->createMock(ConnectivityService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function makeController(?AppConfig $appConfig = null, ?IRequest $request = null): SettingsController {
		return new SettingsController(
			'richdocuments',
			$request ?? $this->createStub(IRequest::class),
			$this->createStub(IL10N::class),
			$appConfig ?? $this->createStub(AppConfig::class),
			$this->config,
			$this->connectivityService,
			$this->createStub(DiscoveryService::class),
			$this->createStub(CapabilitiesService::class),
			$this->createStub(DemoService::class),
			$this->fontService,
			$this->settingsService,
			$this->logger,
			$this->createStub(IURLGenerator::class),
			$this->wopiMapper,
			$this->permissionManager,
			'admin',
			$this->createStub(TemplateManager::class),
			$this->auditService,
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

	public function testGetSettingsFileLogsUnexpectedErrors(): void {
		$this->givenSettingsToken('admin');
		$exception = new \RuntimeException('storage failure');
		$this->settingsService->method('getSettingsFile')->willThrowException($exception);
		$this->logger->expects($this->once())
			->method('error')
			->with($this->anything(), $this->callback(fn (array $context): bool => ($context['exception'] ?? null) === $exception));

		$response = $this->makeController()->getSettingsFile('systemconfig', 'token', 'wordbook', 'shared.dic');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	public function testGetSettingsFileLogsMissingFilesAtDebug(): void {
		$this->givenSettingsToken('admin');
		$exception = new NotFoundException();
		$this->settingsService->method('getSettingsFile')->willThrowException($exception);
		$this->logger->expects($this->never())->method('error');
		$this->logger->expects($this->once())
			->method('debug')
			->with($this->anything(), $this->callback(fn (array $context): bool => ($context['exception'] ?? null) === $exception));

		$response = $this->makeController()->getSettingsFile('systemconfig', 'token', 'wordbook', 'missing.dic');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	#[DataProvider('dataInvalidSettingsToken')]
	public function testGetSettingsFileRejectsInvalidTokensAtDebug(\Exception $exception): void {
		$this->wopiMapper->method('getWopiForToken')->willThrowException($exception);
		$this->logger->expects($this->never())->method('error');
		$this->logger->expects($this->once())
			->method('debug')
			->with($this->anything(), $this->callback(fn (array $context): bool => ($context['exception'] ?? null) === $exception));

		$response = $this->makeController()->getSettingsFile('systemconfig', 'token', 'wordbook', 'shared.dic');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	public static function dataInvalidSettingsToken(): array {
		return [
			'expired token' => [new ExpiredTokenException('Token expired')],
			'unknown token' => [new UnknownTokenException('Could not find token.')],
		];
	}

	public function testAccessCheckSendsContentLength(): void {
		$response = $this->makeController()->accessCheck();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('OK', $response->render());
		$this->assertSame('2', $response->getHeaders()['Content-Length']);
	}

	#[DataProvider('dataSetSettingsWopiAccessCheck')]
	public function testSetSettingsOnlyChecksWopiAccessWhenWopiUrlChanges(?string $wopiUrl, int $expectedChecks): void {
		$this->connectivityService->expects($this->once())->method('testDiscovery');
		$this->connectivityService->expects($this->once())->method('testCapabilities');
		$this->connectivityService->expects($this->exactly($expectedChecks))->method('testWopiAccess');

		$response = $this->makeController()->setSettings(
			$wopiUrl, null, null, null, null, null, null, null, null, 'client-id', 'secret',
		);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public static function dataSetSettingsWopiAccessCheck(): array {
		return [
			'wopi_url unchanged' => [null, 0],
			'wopi_url changed' => ['https://collabora.example', 1],
		];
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
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(fn (string $url): string => 'https://cloud.example' . $url);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(true);
		$capabilities = $this->createMock(Capabilities::class);
		$capabilities->method('getCapabilities')->willReturn(['richdocuments' => []]);

		$this->makeController($appConfig)->setupCode($urlGenerator, $appManager, $capabilities);
	}

	public function testSetSettingsAuditsTheKeysThatChanged(): void {
		$this->expectAuditLog(
			'richdocuments.admin_settings.updated',
			'Collabora admin settings were updated: changed keys "%s"',
			['keys' => 'wopi_url, disable_certificate_verification, edit_groups, esignature_secret'],
		);

		$this->makeController()->setSettings(
			'https://collabora.example', null, true, 'editors', null, null, null, null, null, null, 'secret',
		);
	}

	/**
	 * The values are written before connectivity is tested and are not rolled back when that test
	 * fails, so the settings really did change and the audit log has to say so.
	 */
	public function testSetSettingsAuditsEvenWhenConnectivityFails(): void {
		$this->connectivityService->method('testDiscovery')
			->willThrowException(new \RuntimeException('Collabora is down'));
		$this->expectAuditLog(
			'richdocuments.admin_settings.updated',
			'Collabora admin settings were updated: changed keys "%s"',
			['keys' => 'wopi_url'],
		);

		$response = $this->makeController()->setSettings(
			'https://collabora.example', null, null, null, null, null, null, null, null, null, null,
		);

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	public function testSetSettingsWithoutChangesDoesNotAudit(): void {
		$this->expectNoAuditLog();

		$this->makeController()->setSettings(null, null, null, null, null, null, null, null, null, null, null);
	}

	public function testUpdateWatermarkSettingsAuditsTheChangedKeys(): void {
		$appConfig = $this->createMock(AppConfig::class);
		$appConfig->method('getAppValue')->willReturnMap([
			['watermark_text', null, 'draft'],
			['watermark_enabled', null, 'yes'],
		]);
		$this->expectAuditLog(
			'richdocuments.watermark_settings.updated',
			'Collabora watermark settings were updated: changed keys "%s"',
			['keys' => 'watermark_text'],
		);

		$response = $this->makeController($appConfig)->updateWatermarkSettings([
			'watermark' => ['text' => 'confidential', 'enabled' => true],
		]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUpdateWatermarkSettingsSkipsUnchangedValues(): void {
		$appConfig = $this->createMock(AppConfig::class);
		$appConfig->method('getAppValue')->willReturn('sales,legal');
		$this->expectNoAuditLog();

		$response = $this->makeController($appConfig)->updateWatermarkSettings([
			'watermark' => ['allGroupsList' => ['sales', 'legal']],
		]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/**
	 * An unsupported key aborts the loop, so the keys written before it stay written and are the
	 * only ones the audit entry may claim.
	 */
	public function testUpdateWatermarkSettingsAuditsOnlyTheKeysWrittenBeforeAnInvalidKey(): void {
		$this->expectAuditLog(
			'richdocuments.watermark_settings.updated',
			'Collabora watermark settings were updated: changed keys "%s"',
			['keys' => 'watermark_text'],
		);

		$response = $this->makeController()->updateWatermarkSettings([
			'watermark' => ['text' => 'confidential', 'nonsense' => 'x', 'enabled' => true],
		]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testUpdateWatermarkSettingsDoesNotAuditWhenNothingWasWritten(): void {
		$this->expectNoAuditLog();

		$response = $this->makeController()->updateWatermarkSettings([
			'watermark' => ['nonsense' => 'x', 'text' => 'confidential'],
		]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	/**
	 * The template folder is a preference, not a credential.
	 */
	public function testSetPersonalSettingsAuditsOnlyTheChangedCredentials(): void {
		$this->expectAuditLog(
			'richdocuments.user_credentials.updated',
			'Collabora user credentials were updated: changed keys "%s"',
			['keys' => 'zoteroAPIKey, documentSigningCert'],
		);

		$this->makeController()->setPersonalSettings('/Templates', 'zotero-key', 'cert', null, null);
	}

	public function testSetPersonalSettingsDoesNotAuditCredentialsThatFailedToSave(): void {
		$this->config->method('setUserValue')->willThrowException(new PreConditionNotMetException());
		$this->expectNoAuditLog();

		$this->makeController()->setPersonalSettings(null, 'zotero-key', 'cert', null, null);
	}

	public function testDeleteFontFileAuditsTheFontName(): void {
		$this->fontService->expects($this->once())
			->method('deleteFontFile')
			->with('AmaticSC-Regular.ttf')
			->willReturn(true);
		$this->expectAuditLog(
			'richdocuments.font.deleted',
			'Collabora font "%s" was deleted',
			['name' => 'AmaticSC-Regular.ttf'],
		);

		$this->makeController()->deleteFontFile('AmaticSC-Regular.ttf');
	}

	/**
	 * Deleting a font that is not there changes nothing, so it must not be reported as a deletion.
	 */
	public function testDeleteFontFileDoesNotAuditAMissingFont(): void {
		$this->fontService->method('deleteFontFile')->willReturn(false);
		$this->expectNoAuditLog();

		$this->makeController()->deleteFontFile('never-uploaded.ttf');
	}

	private function expectAuditLog(string $operation, string $message, array $parameters): void {
		$this->auditService->expects($this->once())
			->method('log')
			->with($operation, $message, $parameters);
	}

	private function expectNoAuditLog(): void {
		$this->auditService->expects($this->never())->method('log');
	}

	public static function dataFontNamesEtag(): array {
		return [
			'matching etag' => [md5('a.ttf/b.otf'), Http::STATUS_NOT_MODIFIED],
			'other etag' => ['other', Http::STATUS_OK],
			'no header' => ['', Http::STATUS_OK],
		];
	}

	#[DataProvider('dataFontNamesEtag')]
	public function testGetFontNamesHonorsIfNoneMatch(string $ifNoneMatch, int $expectedStatus): void {
		$this->fontService->method('getFontFileNames')->willReturn(['a.ttf', 'b.otf']);
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('If-None-Match')->willReturn($ifNoneMatch);

		$response = $this->makeController(request: $request)->getFontNames();

		$this->assertSame($expectedStatus, $response->getStatus());
		$this->assertSame($expectedStatus === Http::STATUS_OK ? ['a.ttf', 'b.otf'] : [], $response->getData());
	}
}

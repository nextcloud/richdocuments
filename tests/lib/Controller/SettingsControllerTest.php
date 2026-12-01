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
	private IRequest $request;
	private IConfig $config;
	private FontService $fontService;

	protected function setUp(): void {
		parent::setUp();

		$this->auditService = $this->createMock(AuditService::class);
		$this->request = $this->createMock(IRequest::class);
		$this->config = $this->createMock(IConfig::class);
		$this->fontService = $this->createMock(FontService::class);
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
		$this->connectivityService = $this->createMock(ConnectivityService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function makeController(?AppConfig $appConfig = null): SettingsController {
		return new SettingsController(
			'richdocuments',
			$this->request,
			$this->createMock(IL10N::class),
			$appConfig ?? $this->createMock(AppConfig::class),
			$this->config,
			$this->connectivityService,
			$this->createMock(DiscoveryService::class),
			$this->createMock(CapabilitiesService::class),
			$this->createMock(DemoService::class),
			$this->fontService,
			$this->settingsService,
			$this->logger,
			$this->createMock(IURLGenerator::class),
			$this->wopiMapper,
			$this->permissionManager,
			'admin',
			$this->createMock(TemplateManager::class),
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
			->with($this->anything(), $this->callback(fn (array $context) => ($context['exception'] ?? null) === $exception));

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
			->with($this->anything(), $this->callback(fn (array $context) => ($context['exception'] ?? null) === $exception));

		$response = $this->makeController()->getSettingsFile('systemconfig', 'token', 'wordbook', 'missing.dic');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	/** @dataProvider dataInvalidSettingsToken */
	public function testGetSettingsFileRejectsInvalidTokensAtDebug(\Exception $exception): void {
		$this->wopiMapper->method('getWopiForToken')->willThrowException($exception);
		$this->logger->expects($this->never())->method('error');
		$this->logger->expects($this->once())
			->method('debug')
			->with($this->anything(), $this->callback(fn (array $context) => ($context['exception'] ?? null) === $exception));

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

	/** @dataProvider dataSetSettingsWopiAccessCheck */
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
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(fn (string $url) => 'https://cloud.example' . $url);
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
		$this->expectAuditLog(
			'richdocuments.watermark_settings.updated',
			'Collabora watermark settings were updated: changed keys "%s"',
			['keys' => 'watermark_text, watermark_enabled'],
		);

		$response = $this->makeController()->updateWatermarkSettings([
			'watermark' => ['text' => 'confidential', 'enabled' => true],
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

	/** @dataProvider dataIframeTokenAudit */
	public function testGenerateIframeTokenAuditsAdminTokensOnly(string $type, bool $audited): void {
		$this->settingsService->method('generateIframeToken')
			->willReturn(['token' => 'settings-token', 'token_ttl' => 1234]);

		$audited
			? $this->expectAuditLog(
				'richdocuments.settings_token.created',
				'A Collabora admin settings token was created for user "%s"',
				['user' => 'admin'],
			)
			: $this->expectNoAuditLog();

		$this->makeController()->generateIframeToken($type);
	}

	public static function dataIframeTokenAudit(): array {
		return [
			'admin token' => ['admin', true],
			'user token' => ['user', false],
		];
	}

	public function testUploadFontFileAuditsTheFontName(): void {
		$this->givenUploadedFontFile('AmaticSC-Regular.ttf', __DIR__ . '/../../../fonts/AmaticSC-Regular.ttf');
		$this->fontService->method('uploadFontFile')->willReturn(['size' => 1234]);
		$this->expectAuditLog(
			'richdocuments.font.uploaded',
			'Collabora font "%s" was uploaded',
			['name' => 'AmaticSC-Regular.ttf'],
		);

		$response = $this->makeController()->uploadFontFile();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUploadFontFileDoesNotAuditARejectedMimeType(): void {
		$this->givenUploadedFontFile('evil.ttf', __FILE__);
		$this->fontService->expects($this->never())->method('uploadFontFile');
		$this->expectNoAuditLog();

		$response = $this->makeController()->uploadFontFile();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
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

	/**
	 * The controller reads the upload in place and never unlinks it, so a real path is enough.
	 */
	private function givenUploadedFontFile(string $name, string $path): void {
		$this->request->method('getUploadedFile')->with('fontfile')->willReturn([
			'error' => UPLOAD_ERR_OK,
			'tmp_name' => $path,
			'name' => $name,
			'type' => 'font/ttf',
		]);
	}
}

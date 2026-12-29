<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Controller;

use OCA\Files_Versions\Versions\IVersionManager;
use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Controller\WopiController;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Db\WopiMapper;
use OCA\Richdocuments\Helper;
use OCA\Richdocuments\Middleware\WOPIMiddleware;
use OCA\Richdocuments\PermissionManager;
use OCA\Richdocuments\Service\AuditService;
use OCA\Richdocuments\Service\CapabilitiesService;
use OCA\Richdocuments\Service\FederationService;
use OCA\Richdocuments\Service\SettingsService;
use OCA\Richdocuments\Service\UserScopeService;
use OCA\Richdocuments\Service\WopiRateLimitService;
use OCA\Richdocuments\TaskProcessingManager;
use OCA\Richdocuments\TemplateManager;
use OCA\Richdocuments\TokenManager;
use OCA\Richdocuments\WOPI\SettingsType;
use OCA\Richdocuments\WOPI\SettingsUrl;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\Constants;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\SystemTag\ISystemTagObjectMapper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WopiControllerTest extends TestCase {
	private const array UPLOAD_RESULT = ['stamp' => 'etag', 'uri' => 'https://localhost/file'];
	private const string DOCUMENT_MIMETYPE = 'application/vnd.oasis.opendocument.text';

	private WopiMapper $wopiMapper;
	private IGroupManager $groupManager;
	private IUserManager $userManager;
	private SettingsService $settingsService;
	private CapabilitiesService $capabilitiesService;
	private IRootFolder $rootFolder;
	private PermissionManager $permissionManager;
	private UserScopeService $userScopeService;
	private IRequest $request;
	private WOPIMiddleware $wopiMiddleware;
	private IConfig $config;
	private AppConfig $appConfig;
	private IConfig $watermarkConfig;
	private AppConfig $watermarkAppConfig;
	private IShareManager $shareManager;
	private ILockManager $lockManager;
	private TokenManager $tokenManager;
	private int $fileOpenCount = 0;
	private int $fileLookups = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->wopiMiddleware = $this->createMock(WOPIMiddleware::class);
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getSystemValueString')->willReturnArgument(1);
		$this->appConfig = $this->createMock(AppConfig::class);
		$this->appConfig->method('getAppValue')->willReturn('');
		$this->watermarkConfig = $this->createMock(IConfig::class);
		$this->watermarkAppConfig = $this->createMock(AppConfig::class);
		$this->shareManager = $this->createMock(IShareManager::class);
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->tokenManager = $this->createMock(TokenManager::class);
		$this->userScopeService = $this->createMock(UserScopeService::class);
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->settingsService = $this->createMock(SettingsService::class);
		$this->capabilitiesService = $this->createMock(CapabilitiesService::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->permissionManager = new PermissionManager(
			$this->watermarkAppConfig,
			$this->watermarkConfig,
			$this->groupManager,
			$this->userManager,
			$this->createStub(IUserSession::class),
			$this->createStub(ISystemTagObjectMapper::class),
		);
	}

	private function makeController(): WopiController {
		return new WopiController(
			'richdocuments',
			$this->request,
			$this->rootFolder,
			$this->createStub(IURLGenerator::class),
			$this->config,
			$this->appConfig,
			$this->tokenManager,
			$this->permissionManager,
			$this->userManager,
			$this->wopiMapper,
			$this->createStub(LoggerInterface::class),
			$this->createStub(TemplateManager::class),
			$this->shareManager,
			$this->userScopeService,
			$this->createStub(FederationService::class),
			$this->createStub(IEncryptionManager::class),
			$this->groupManager,
			$this->lockManager,
			$this->createStub(IEventDispatcher::class),
			$this->createStub(AuditService::class),
			$this->createStub(TaskProcessingManager::class),
			$this->settingsService,
			$this->capabilitiesService,
			$this->createStub(Helper::class),
			$this->createStub(WopiRateLimitService::class),
			$this->wopiMiddleware,
		);
	}

	/**
	 * Registers the token that {@see WopiMapper::getWopiForToken()} will resolve.
	 */
	private function givenToken(int $tokenType, ?string $editorUid, bool $isAdmin = false, bool $userExists = true, bool $canWrite = false, ?string $guestDisplayname = null, bool $hideDownload = false, ?string $share = null): void {
		$wopi = new Wopi();
		$wopi->setToken('token');
		$wopi->setTokenType($tokenType);
		$wopi->setEditorUid($editorUid);
		$wopi->setOwnerUid($editorUid ?? '');
		$wopi->setFileid(1);
		$wopi->setVersion('0');
		$wopi->setCanwrite($canWrite);
		$wopi->setGuestDisplayname($guestDisplayname);
		$wopi->setHideDownload($hideDownload);
		$wopi->setServerHost('https://localhost/');
		$wopi->setShare($share);

		$this->wopiMapper->method('getWopiForToken')->willReturn($wopi);
		$this->groupManager->method('isAdmin')->willReturn($isAdmin);
		$this->userManager->method('userExists')->willReturn($userExists);
	}

	/**
	 * Registers the file that the WOPI token resolves to for a write.
	 */
	private function givenWritableFile(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('free_space')->willReturn(1024);

		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('files/document.odt');
		$file->method('getMTime')->willReturn(0);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')->willReturn([$file]);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
	}

	/**
	 * Registers the file that the WOPI token resolves to for a read. Reads are counted
	 * rather than forbidden, because getFile() catches the mock's exception and returns
	 * the same 403 the test expects.
	 */
	private function givenReadableFile(bool $watermarked = false): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(1);
		$file->method('getSize')->willReturn(1024);
		$file->method('fopen')->willReturnCallback(function () {
			$this->fileOpenCount++;

			return fopen('php://memory', 'rb');
		});

		if ($watermarked) {
			$file->method('getMimetype')->willReturn(self::DOCUMENT_MIMETYPE);
			$this->watermarkAppConfig->method('getMimeTypes')->willReturn([self::DOCUMENT_MIMETYPE]);
			$this->watermarkConfig->method('getAppValue')->willReturn('yes');
		}

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')->willReturn([$file]);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
	}

	/**
	 * Shapes the request like one made by the token holder's browser, which always sends
	 * Sec-Fetch-* headers where Collabora sends none.
	 */
	private function givenBrowserRequest(string $range = ''): void {
		$this->request->method('getHeader')->willReturnCallback(
			fn (string $name): string => match ($name) {
				'Sec-Fetch-Dest' => 'empty',
				'Range' => $range,
				default => '',
			}
		);
	}

	private function assertContentsRefused(Http\Response $response): void {
		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(0, $this->fileOpenCount, 'The document was read despite being refused');
	}

	private function assertContentsServed(Http\Response $response): void {
		$this->assertInstanceOf(StreamResponse::class, $response);
		$this->assertSame(1, $this->fileOpenCount, 'The document was not read');
	}

	private function settingsPath(SettingsType $type, string $category = 'wordbook', string $name = 'x.dic'): string {
		return '/settings/' . $type->value . '/' . $category . '/' . $name;
	}

	/**
	 * Calls one of the settings endpoints for $type. The read endpoint takes the type directly
	 * while the write endpoints carry it inside the settings path.
	 */
	private function callSettingsEndpoint(string $endpoint, SettingsType $type): JSONResponse {
		$controller = $this->makeController();

		return match ($endpoint) {
			'getSettings' => $controller->getSettings($type->value, 'token'),
			'uploadSettingsFile' => $controller->uploadSettingsFile($this->settingsPath($type), 'token'),
			'deleteSettingsFile' => $controller->deleteSettingsFile($this->settingsPath($type), 'token'),
		};
	}

	/**
	 * Asserts that the request never reached the service behind any settings endpoint.
	 */
	private function expectNoSettingsAccess(): void {
		$this->settingsService->expects($this->never())->method('generateSettingsConfig');
		$this->settingsService->expects($this->never())->method('uploadFile');
		$this->settingsService->expects($this->never())->method('deleteSettingsFile');
	}

	public static function settingsEndpointProvider(): array {
		return [
			'read' => ['getSettings'],
			'upload' => ['uploadSettingsFile'],
			'delete' => ['deleteSettingsFile'],
		];
	}

	public static function writeEndpointProvider(): array {
		return [
			'upload' => ['uploadSettingsFile'],
			'delete' => ['deleteSettingsFile'],
		];
	}

	public static function unsupportedTokenTypeProvider(): array {
		$cases = [];
		foreach (self::settingsEndpointProvider() as $endpointName => [$endpoint]) {
			foreach ([
				'guest' => Wopi::TOKEN_TYPE_GUEST,
				'remote user' => Wopi::TOKEN_TYPE_REMOTE_USER,
				'remote guest' => Wopi::TOKEN_TYPE_REMOTE_GUEST,
				'initiator' => Wopi::TOKEN_TYPE_INITIATOR,
			] as $tokenName => $tokenType) {
				$cases[$endpointName . ' / ' . $tokenName] = [$endpoint, $tokenType];
			}
		}
		return $cases;
	}

	/**
	 * Settings are only reachable with a settings token or with the document token of the editor
	 * session the settings iframe runs in.
	 *
	 * @dataProvider unsupportedTokenTypeProvider
	 */
	public function testSettingsEndpointsRejectUnsupportedTokenTypes(string $endpoint, int $tokenType): void {
		$this->givenToken($tokenType, 'alice');
		$this->expectNoSettingsAccess();

		$response = $this->callSettingsEndpoint($endpoint, SettingsType::UserConfig);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * User settings are stored per user, so a token naming no existing account, such as the
	 * synthetic user of a public session, must not reach them.
	 *
	 * @dataProvider settingsEndpointProvider
	 */
	public function testSettingsEndpointsRejectUserConfigForUnknownUser(string $endpoint): void {
		$this->givenToken(Wopi::TOKEN_TYPE_SETTING_AUTH, 'Guest-a1b2c3d4', userExists: false);
		$this->expectNoSettingsAccess();

		$response = $this->callSettingsEndpoint($endpoint, SettingsType::UserConfig);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * A token with no editor at all has to be treated like the empty user it is, rather than
	 * reaching the service or failing on the null.
	 *
	 * @dataProvider settingsEndpointProvider
	 */
	public function testSettingsEndpointsRejectUserConfigForTokenWithoutEditor(string $endpoint): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, null, userExists: false);
		$this->expectNoSettingsAccess();

		$response = $this->callSettingsEndpoint($endpoint, SettingsType::UserConfig);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * The document token is not scoped to the settings session, so admin rights alone must not let
	 * it reach instance wide configuration.
	 *
	 * @dataProvider writeEndpointProvider
	 */
	public function testWriteEndpointsRejectSystemConfigForUserToken(string $endpoint): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'admin', isAdmin: true);
		$this->expectNoSettingsAccess();

		$response = $this->callSettingsEndpoint($endpoint, SettingsType::SystemConfig);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * @dataProvider writeEndpointProvider
	 */
	public function testWriteEndpointsRejectSystemConfigForNonAdmin(string $endpoint): void {
		$this->givenToken(Wopi::TOKEN_TYPE_SETTING_AUTH, 'alice', isAdmin: false);
		$this->expectNoSettingsAccess();

		$response = $this->callSettingsEndpoint($endpoint, SettingsType::SystemConfig);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public static function invalidSettingsPathProvider(): array {
		$cases = [];
		foreach (self::writeEndpointProvider() as $endpointName => [$endpoint]) {
			foreach ([
				'unrelated appdata folder' => '/settings/fonts/overview/x.png',
				'case variant of systemconfig' => '/settings/SystemConfig/wordbook/x.dic',
				'not a settings path' => '/nonsense',
				'incomplete path' => '/settings/userconfig/wordbook',
			] as $caseName => $fileId) {
				$cases[$endpointName . ' / ' . $caseName] = [$endpoint, $fileId];
			}
		}
		return $cases;
	}

	/**
	 * The write endpoints take the type from the settings path, so an unknown type and a path that
	 * is no settings path at all both have to be refused before anything is written.
	 *
	 * @dataProvider invalidSettingsPathProvider
	 */
	public function testWriteEndpointsRejectInvalidSettingsPath(string $endpoint, string $fileId): void {
		$this->givenToken(Wopi::TOKEN_TYPE_SETTING_AUTH, 'admin', isAdmin: true);
		$this->expectNoSettingsAccess();

		$response = $this->makeController()->$endpoint($fileId, 'token');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public static function unknownReadTypeProvider(): array {
		return [
			'another user config directory' => ['userconfig/victim'],
			'unrelated appdata folder' => ['fonts'],
			'case variant of systemconfig' => ['SystemConfig'],
			'traversal' => ['../fonts'],
			'empty' => [''],
		];
	}

	/**
	 * The read endpoint takes the type straight from the query, where a nested type would otherwise
	 * list another user's settings directory.
	 *
	 * @dataProvider unknownReadTypeProvider
	 */
	public function testGetSettingsRejectsUnknownType(string $type): void {
		$this->givenToken(Wopi::TOKEN_TYPE_SETTING_AUTH, 'alice');
		$this->expectNoSettingsAccess();

		$response = $this->makeController()->getSettings($type, 'token');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	/**
	 * Collabora reads settings and rounds presets back to the host with the document token, so a
	 * user token has to keep working for userconfig.
	 */
	public function testGetSettingsAcceptsUserTokenForUserConfig(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice');
		$this->settingsService->expects($this->once())
			->method('generateSettingsConfig')
			->with(SettingsType::UserConfig->value, 'alice')
			->willReturn(['kind' => 'user']);

		$response = $this->callSettingsEndpoint('getSettings', SettingsType::UserConfig);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/**
	 * Shared settings are instance wide and carry no user, so a public session must still read them.
	 */
	public function testGetSettingsAllowsSystemConfigForEmptyUser(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_SETTING_AUTH, '', userExists: false);
		$this->settingsService->expects($this->once())
			->method('generateSettingsConfig')
			->with(SettingsType::SystemConfig->value, '')
			->willReturn(['kind' => 'shared']);

		$response = $this->callSettingsEndpoint('getSettings', SettingsType::SystemConfig);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/**
	 * The target directory comes from the token, never from the request, so a crafted path cannot
	 * name another user's settings.
	 */
	public function testUploadSettingsFileWritesOnlyToTokenOwnersDirectory(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice');
		$this->settingsService->expects($this->once())
			->method('uploadFile')
			->with(
				$this->callback(fn (SettingsUrl $url): bool => $url->getSettingsType() === SettingsType::UserConfig),
				$this->anything(),
				'alice',
			)
			->willReturn(self::UPLOAD_RESULT);

		$response = $this->makeController()->uploadSettingsFile(
			$this->settingsPath(SettingsType::UserConfig, 'victim', 'wordbook/x.dic'),
			'token',
		);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testDeleteSettingsFileDeletesOnlyFromTokenOwnersDirectory(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice');
		$this->settingsService->expects($this->once())
			->method('deleteSettingsFile')
			->with(SettingsType::UserConfig->value, 'victim', 'wordbook/x.dic', 'alice');

		$response = $this->makeController()->deleteSettingsFile(
			$this->settingsPath(SettingsType::UserConfig, 'victim', 'wordbook/x.dic'),
			'token',
		);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUploadSettingsFileAcceptsSettingsAuthForSystemConfig(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_SETTING_AUTH, 'admin', isAdmin: true);
		$this->settingsService->expects($this->once())->method('uploadFile')->willReturn(self::UPLOAD_RESULT);

		$response = $this->callSettingsEndpoint('uploadSettingsFile', SettingsType::SystemConfig);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testDeleteSettingsFileAcceptsSettingsAuthForSystemConfig(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_SETTING_AUTH, 'admin', isAdmin: true);
		$this->settingsService->expects($this->once())->method('deleteSettingsFile');

		$response = $this->callSettingsEndpoint('deleteSettingsFile', SettingsType::SystemConfig);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/**
	 * A public session has no user, so the settings token handed to Collabora must not be bound to
	 * the synthetic guest id that is only used as a display name.
	 */
	public function testCheckFileInfoBindsSettingsTokenToTheRealEditor(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_GUEST, null, userExists: false);
		$this->capabilitiesService->method('hasSettingIframeSupport')->willReturn(true);

		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('document.odt');
		$file->method('getSize')->willReturn(1);
		$file->method('getMTime')->willReturn(0);
		$file->method('getId')->willReturn(1);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')->willReturn([$file]);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->settingsService->expects($this->once())
			->method('generateIframeToken')
			->with('user', '')
			->willReturn(['token' => 'settings-token', 'token_ttl' => 0]);
		$this->settingsService->method('getFolderEtag')->willReturn('etag');
		$this->settingsService->method('getPresentationFolderEtag')->willReturn('etag');

		$response = $this->makeController()->checkFileInfo('1_instanceid', 'token');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertArrayNotHasKey('UserSettings', $response->getData());
	}

	/**
	 * A logged-in user opening a public link has no sharing sidebar to open, but is still
	 * shown under their own name.
	 */
	public function testCheckFileInfoTreatsAPublicLinkAsPublicForALoggedInUser(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', share: 'share-token');
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($this->givenFileForCheckFileInfo());
		$this->shareManager->method('getShareByToken')->with('share-token')->willReturn($share);

		$data = $this->makeController()->checkFileInfo('1_instanceid', 'token')->getData();

		$this->assertFalse($data['EnableShare']);
		$this->assertTrue($data['IsAnonymousUser']);
		$this->assertSame('alice', $data['UserId']);
		$this->assertSame('Alice', $data['UserFriendlyName']);
	}

	public function testCheckFileInfoKeepsTheEmailInTheWatermarkOfAPublicLinkForALoggedInUser(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', share: 'share-token');
		$this->appConfig = $this->createMock(AppConfig::class);
		$this->appConfig->method('getAppValue')->with('watermark_text')->willReturn('{userId} {userDisplayName} {email}');
		$this->watermarkAppConfig->method('getMimeTypes')->willReturn([self::DOCUMENT_MIMETYPE]);
		$this->watermarkConfig->method('getAppValue')->willReturn('yes');
		$file = $this->givenFileForCheckFileInfo();
		$file->method('getMimetype')->willReturn(self::DOCUMENT_MIMETYPE);
		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getNode')->willReturn($file);
		$this->shareManager->method('getShareByToken')->with('share-token')->willReturn($share);

		$data = $this->makeController()->checkFileInfo('1_instanceid', 'token')->getData();

		$this->assertSame('alice Alice alice@example.com', $data['WatermarkText']);
	}

	public function testCheckFileInfoEnablesSharingForAnInternalToken(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice');
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')->willReturn([$this->givenFileForCheckFileInfo()]);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$data = $this->makeController()->checkFileInfo('1_instanceid', 'token')->getData();

		$this->assertTrue($data['EnableShare']);
		$this->assertFalse($data['IsAnonymousUser']);
		$this->assertSame('alice', $data['UserId']);
		$this->assertSame('Alice', $data['UserFriendlyName']);
	}

	/**
	 * File versions are not offered on a public link, so their contents follow the same rule
	 * whether or not the visitor is logged in.
	 */
	public function testGetFileRefusesAVersionOnAPublicLinkForALoggedInUser(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', share: 'share-token');
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($this->givenFileForCheckFileInfo());
		$this->shareManager->method('getShareByToken')->with('share-token')->willReturn($share);

		$versionManager = $this->createMock(IVersionManager::class);
		$versionManager->expects($this->never())->method('getVersionFile');

		$response = $this->getFileWithVersionManager($versionManager, '1_instanceid_42');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testGetFileServesAVersionForAnInternalToken(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice');
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')->willReturn([$this->givenFileForCheckFileInfo()]);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$versionFile = $this->createMock(File::class);
		$versionFile->method('getSize')->willReturn(0);
		$versionManager = $this->createMock(IVersionManager::class);
		$versionManager->expects($this->once())
			->method('getVersionFile')
			->with($this->anything(), $this->anything(), '42')
			->willReturn($versionFile);
		$response = $this->getFileWithVersionManager($versionManager, '1_instanceid_42');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	private function getFileWithVersionManager(IVersionManager $versionManager, string $fileId): Http\Response {
		$versionsContainer = \OC::$server->getRegisteredAppContainer('files_versions');
		$originalVersionManager = $versionsContainer->get(IVersionManager::class);
		$versionsContainer->registerService(IVersionManager::class, fn () => $versionManager);

		try {
			return $this->makeController()->getFile($fileId, 'token');
		} finally {
			$versionsContainer->registerService(IVersionManager::class, fn () => $originalVersionManager);
		}
	}

	private function givenFileForCheckFileInfo(): File&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('getDisplayName')->willReturn('Alice');
		$user->method('getEMailAddress')->willReturn('alice@example.com');
		$this->userManager->method('get')->willReturn($user);

		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('document.odt');
		$file->method('getId')->willReturn(1);
		return $file;
	}

	/**
	 * A guest has no account to record the change under, so without naming the
	 * actor the activity ends up attributed to nobody.
	 */
	public function testPutFileRecordsTheChangeUnderTheGuestName(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_GUEST, null, canWrite: true, guestDisplayname: 'Alice (Guest)');
		$this->givenWritableFile();

		$this->userScopeService->expects($this->once())
			->method('setActivityActor')
			->with('Alice (Guest)');

		$response = $this->makeController()->putFile('1_instanceid', 'token');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/**
	 * An editor with an account is recorded under that account, not under a name.
	 */
	public function testPutFileDoesNotRenameTheActorForAnAccount(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', canWrite: true);
		$this->givenWritableFile();

		$this->userScopeService->expects($this->never())->method('setActivityActor');

		$response = $this->makeController()->putFile('1_instanceid', 'token');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/**
	 * The access token is handed to the browser too, so under secure view it must not
	 * serve contents to the token holder's own browser.
	 *
	 * @test
	 */
	public function getFileRefusesSecureViewForABrowserRequest(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', hideDownload: true);
		$this->givenReadableFile();
		$this->givenBrowserRequest();

		$this->assertContentsRefused($this->makeController()->getFile('1_instanceid', 'token'));
	}

	/**
	 * The range branch reads the document through a separate code path.
	 *
	 * @test
	 */
	public function getFileRefusesSecureViewForABrowserRangeRequest(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', hideDownload: true);
		$this->givenReadableFile();
		$this->givenBrowserRequest(range: 'bytes=0-1023');

		$this->assertContentsRefused($this->makeController()->getFile('1_instanceid', 'token'));
	}

	/**
	 * Secure view is reached through the token or through the watermark configuration,
	 * and both have to be answered the same way.
	 *
	 * @test
	 */
	public function getFileRefusesAWatermarkedFileForABrowserRequest(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice');
		$this->givenReadableFile(watermarked: true);
		$this->givenBrowserRequest();

		$this->assertContentsRefused($this->makeController()->getFile('1_instanceid', 'token'));
	}

	/**
	 * A public link visitor holds nothing but the token.
	 *
	 * @test
	 */
	public function getFileRefusesSecureViewForAnUnauthenticatedVisitor(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_GUEST, null, hideDownload: true);
		$this->givenReadableFile();
		$this->givenBrowserRequest();

		$this->assertContentsRefused($this->makeController()->getFile('1_instanceid', 'token'));
	}

	/**
	 * Stock CODE publishes no proof key and configures no allow list, so no request can
	 * be trusted and only the header shape is left to go by.
	 *
	 * @test
	 */
	public function getFileServesSecureViewToTheEditorWhenNoRequestCanBeTrusted(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', hideDownload: true);
		$this->givenReadableFile();
		$this->wopiMiddleware->method('isTrustedWopiServer')->willReturn(false);

		$this->assertContentsServed($this->makeController()->getFile('1_instanceid', 'token'));
	}

	/**
	 * A proven Collabora request is served whatever headers it carries.
	 *
	 * @test
	 */
	public function getFileServesSecureViewToAVerifiedWopiServer(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', hideDownload: true);
		$this->givenReadableFile();
		$this->givenBrowserRequest();
		$this->wopiMiddleware->method('isTrustedWopiServer')->willReturn(true);

		$this->assertContentsServed($this->makeController()->getFile('1_instanceid', 'token'));
	}

	/**
	 * A file that is not in secure view carries no download restriction, so the browser
	 * of the token holder may read it.
	 *
	 * @test
	 */
	public function getFileServesAFileThatIsNotInSecureView(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice');
		$this->givenReadableFile();
		$this->givenBrowserRequest();

		$this->assertContentsServed($this->makeController()->getFile('1_instanceid', 'token'));
	}

	public function testUsesTheSessionThatTheMiddlewareValidated(): void {
		$wopi = new Wopi();
		$wopi->setToken('token');
		$wopi->setFileid(1);
		$wopi->setEditorUid('alice');
		$this->wopiMiddleware->method('getValidatedWopi')->with('token')->willReturn($wopi);
		$this->wopiMapper->expects($this->never())->method('getWopiForToken');
		$this->givenReadableFile();

		$this->assertContentsServed($this->makeController()->getFile('1_instanceid', 'token'));
	}

	public function testCheckFileInfoLooksUpTheShareOnceForAllSecureViewFlags(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice');
		$this->wopiMapper->getWopiForToken('token')->setShare('link');
		$this->watermarkAppConfig->method('getMimeTypes')->willReturn([self::DOCUMENT_MIMETYPE]);
		$this->watermarkConfig->method('getAppValue')->willReturn('yes');
		$file = $this->mockFile('/bob/files/document.odt');
		$file->method('getMimetype')->willReturn(self::DOCUMENT_MIMETYPE);
		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getNode')->willReturn($file);
		// once to find the file and once for the watermark decision
		$this->shareManager->expects($this->exactly(2))->method('getShareByToken')->with('link')->willReturn($share);

		$response = $this->makeController()->checkFileInfo('1_instanceid', 'token');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		foreach (['UserCanNotWriteRelative', 'DisablePrint', 'DisableExport', 'DisableCopy', 'HideExportOption', 'HidePrintOption'] as $flag) {
			$this->assertTrue($data[$flag], $flag);
		}
		$this->assertArrayHasKey('WatermarkText', $data);
	}

	public function testHiddenDownloadIsReportedWithoutAWatermark(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', hideDownload: true);
		$this->givenFiles($this->mockFile('/alice/files/document.odt'));

		$data = $this->makeController()->checkFileInfo('1_instanceid', 'token')->getData();

		$this->assertTrue($data['UserCanNotWriteRelative']);
		$this->assertTrue($data['DisableExport']);
		$this->assertArrayNotHasKey('WatermarkText', $data);
	}

	private function mockFile(string $path, int $permissions = Constants::PERMISSION_ALL): File&MockObject {
		$storage = $this->createMock(IStorage::class);
		$storage->method('free_space')->willReturn(1024);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(1);
		$file->method('getPath')->willReturn($path);
		$file->method('getName')->willReturn(basename($path));
		$file->method('getExtension')->willReturn('odt');
		$file->method('getPermissions')->willReturn($permissions);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('files/' . basename($path));
		$file->method('getMTime')->willReturn(0);

		return $file;
	}

	/**
	 * Every lookup of the file takes the next result, the last one is repeated.
	 *
	 * @param File|list<File> ...$lookups
	 */
	private function givenFiles(File|array ...$lookups): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getPath')->willReturn('/alice/files');
		$userFolder->method('getById')->willReturnCallback(function () use (&$lookups): array {
			$this->fileLookups++;
			$found = count($lookups) > 1 ? array_shift($lookups) : reset($lookups);

			return is_array($found) ? $found : [$found];
		});
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$this->rootFolder->method('nodeExists')->willReturn(true);
		$this->rootFolder->method('getNonExistingName')->willReturnArgument(0);
	}

	/**
	 * Records the files that Collabora's own lock is lifted for.
	 *
	 * @param list<File> $unlocked
	 */
	private function recordLockScopes(array &$unlocked): void {
		$this->lockManager->method('runInScope')->willReturnCallback(
			function (LockContext $context, callable $callback) use (&$unlocked): void {
				$unlocked[] = $context->getNode();
				$callback();
			}
		);
	}

	private function givenOverride(string $override, string $header, string $value): void {
		$this->request->method('getHeader')->willReturnCallback(
			fn (string $name): string => match ($name) {
				'X-WOPI-Override' => $override,
				$header => $value,
				default => '',
			}
		);
		$newToken = new Wopi();
		$newToken->setToken('new-token');
		$this->tokenManager->method('generateWopiToken')->willReturn($newToken);
	}

	public function testPutFileLooksUpTheFileOnce(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', canWrite: true);
		$file = $this->mockFile('/alice/files/document.odt');
		$file->expects($this->once())->method('putContent');
		$this->givenFiles($file);
		$unlocked = [];
		$this->recordLockScopes($unlocked);

		$response = $this->makeController()->putFile('1_instanceid', 'token');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $this->fileLookups);
		$this->assertSame([$file], $unlocked);
	}

	public function testPutFileWritesThroughTheWritableMount(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', canWrite: true);
		$shared = $this->mockFile('/alice/files/document.odt', Constants::PERMISSION_READ);
		$shared->expects($this->never())->method('putContent');
		$inTeamFolder = $this->mockFile('/alice/files/Team/document.odt');
		$inTeamFolder->expects($this->once())->method('putContent');
		$this->givenFiles([$shared, $inTeamFolder]);
		$unlocked = [];
		$this->recordLockScopes($unlocked);

		$response = $this->makeController()->putFile('1_instanceid', 'token');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([$inTeamFolder], $unlocked);
	}

	public function testSaveAsLooksUpTheOpenedFileAgainInTheNewFilesystemScope(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', canWrite: true);
		$opened = $this->mockFile('/alice/files/document.odt');
		$openedInNewScope = $this->mockFile('/alice/files/document.odt');
		$this->givenFiles($opened, $openedInNewScope);
		$this->givenOverride('PUT_RELATIVE', 'X-WOPI-SuggestedTarget', 'copy.odt');
		$copy = $this->mockFile('/alice/files/copy.odt');
		$copy->expects($this->once())->method('putContent');
		$this->rootFolder->expects($this->once())->method('newFile')->with('/alice/files/copy.odt')->willReturn($copy);
		$unlocked = [];
		$this->recordLockScopes($unlocked);

		$response = $this->makeController()->postFile('1_instanceid', 'token');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('copy.odt', $response->getData()['Name']);
		$this->assertSame([$openedInNewScope], $unlocked);
	}

	public function testRenameLooksUpTheRenamedFileAgain(): void {
		$this->givenToken(Wopi::TOKEN_TYPE_USER, 'alice', canWrite: true);
		$opened = $this->mockFile('/alice/files/document.odt');
		$renamed = $this->mockFile('/alice/files/renamed.odt');
		$renamedInNewScope = $this->mockFile('/alice/files/renamed.odt');
		$opened->expects($this->once())->method('move')->with('/alice/files/renamed.odt')->willReturn($renamed);
		$renamed->expects($this->once())->method('putContent');
		$this->givenFiles($opened, $renamedInNewScope);
		$this->givenOverride('RENAME_FILE', 'X-WOPI-RequestedName', 'renamed');
		$unlocked = [];
		$this->recordLockScopes($unlocked);

		$response = $this->makeController()->postFile('1_instanceid', 'token');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('renamed.odt', $response->getData()['Name']);
		$this->assertSame([$opened, $renamedInNewScope], $unlocked);
	}
}

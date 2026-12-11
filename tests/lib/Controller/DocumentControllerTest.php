<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Controller;

use OCA\DAV\Connector\Sabre\PublicAuth;
use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Controller\DocumentController;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Service\FederationService;
use OCA\Richdocuments\Service\InitialStateService;
use OCA\Richdocuments\Service\SecureViewService;
use OCA\Richdocuments\TemplateManager;
use OCA\Richdocuments\TokenManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\PublicShareController;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DocumentControllerTest extends TestCase {
	private const FILE_ID = 42;
	private const USER_ID = 'user1';

	private DocumentController $controller;
	private TokenManager $tokenManager;
	private TemplateManager $templateManager;
	private FederationService $federationService;
	private IRootFolder $rootFolder;
	private ISession $session;
	private IShareManager $shareManager;
	private InitialStateService $initialStateService;
	private SecureViewService $secureViewService;
	private string $openLocalEditorSetting = 'yes';

	public function setUp(): void {
		parent::setUp();

		$this->tokenManager = $this->createMock(TokenManager::class);
		$this->templateManager = $this->createMock(TemplateManager::class);
		$this->federationService = $this->createMock(FederationService::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->session = $this->createMock(ISession::class);
		$this->shareManager = $this->createMock(IShareManager::class);
		$this->initialStateService = $this->createMock(InitialStateService::class);
		$this->secureViewService = $this->createMock(SecureViewService::class);
		$appConfig = $this->createMock(AppConfig::class);
		$appConfig->method('getAppValue')->willReturnCallback(
			fn (string $key, $default = null) => $key === 'open_local_editor'
				? $this->openLocalEditorSetting
				: $default,
		);

		$this->controller = new DocumentController(
			'richdocuments',
			$this->createMock(IRequest::class),
			$this->createMock(IConfig::class),
			$appConfig,
			$this->shareManager,
			$this->tokenManager,
			$this->rootFolder,
			$this->session,
			self::USER_ID,
			$this->createMock(LoggerInterface::class),
			$this->templateManager,
			$this->federationService,
			$this->initialStateService,
			$this->createMock(IURLGenerator::class),
			$this->secureViewService,
		);
	}

	/**
	 * Wire up the happy path of token(): an own (non-shared, non-federated,
	 * non-template) file for which TokenManager hands back the given Wopi.
	 */
	private function expectTokenFor(Wopi $wopi): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(self::FILE_ID);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with(self::FILE_ID)->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);

		$this->federationService->method('getRemoteRedirectURL')->willReturn(null);
		$this->templateManager->method('getTemplateSource')->willReturn(null);

		$this->tokenManager->method('generateWopiToken')->willReturn($wopi);
		$this->tokenManager->method('getUrlSrc')->willReturn('https://collabora.example.com/browser/dist/cool.html');

		$this->session->method('get')->willReturn(null);
	}

	private function makeWopi(string $token, int $expiry, bool $hideDownload = false): Wopi {
		return Wopi::fromParams([
			'fileid' => self::FILE_ID,
			'token' => $token,
			'expiry' => $expiry,
			'hideDownload' => $hideDownload,
		]);
	}

	/**
	 * Collabora needs the expiry to arm its refresh timer. The value is the
	 * absolute expiry from the Wopi record, not a remaining lifetime — the
	 * frontend converts it straight to milliseconds for Collabora.
	 *
	 * @test
	 */
	public function tokenResponseIncludesTtl(): void {
		$expiry = 1700000000;
		$this->expectTokenFor($this->makeWopi('wopi-token-abc123', $expiry));

		$response = $this->controller->token(self::FILE_ID);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('wopi-token-abc123', $data['token']);
		$this->assertSame($expiry, $data['token_ttl']);
	}

	/**
	 * @test
	 */
	public function tokenResponseAllowsOpeningLocallyForRegularFiles(): void {
		$this->expectTokenFor($this->makeWopi('wopi-token-abc123', 1700000000));
		$this->secureViewService->method('shouldSecureNode')->willReturn(false);

		$data = $this->controller->token(self::FILE_ID)->getData();

		$this->assertTrue($data['canOpenLocally']);
	}

	/**
	 * Opening locally hands the file to the desktop client, which downloads it.
	 * Secure View exists to prevent exactly that, so the frontend must not offer
	 * the handover for a watermarked file.
	 *
	 * @test
	 */
	public function tokenResponseDisallowsOpeningLocallyForSecureViewFiles(): void {
		$this->expectTokenFor($this->makeWopi('wopi-token-abc123', 1700000000));
		$this->secureViewService->method('shouldSecureNode')->willReturn(true);

		$data = $this->controller->token(self::FILE_ID)->getData();

		$this->assertFalse($data['canOpenLocally']);
	}

	/**
	 * A share with downloads disabled sets hideDownload on the WOPI token
	 * without necessarily triggering a watermark, and must block the handover
	 * just the same.
	 *
	 * @test
	 */
	public function tokenResponseDisallowsOpeningLocallyWhenDownloadIsHidden(): void {
		$this->expectTokenFor($this->makeWopi('wopi-token-abc123', 1700000000, true));
		$this->secureViewService->method('shouldSecureNode')->willReturn(false);

		$data = $this->controller->token(self::FILE_ID)->getData();

		$this->assertFalse($data['canOpenLocally']);
	}

	/**
	 * The admin can turn the handover off instance-wide, which the per-file
	 * answer has to carry since the frontend no longer reads the setting itself.
	 *
	 * @test
	 */
	public function tokenResponseDisallowsOpeningLocallyWhenTheAdminDisabledIt(): void {
		$this->expectTokenFor($this->makeWopi('wopi-token-abc123', 1700000000));
		$this->secureViewService->method('shouldSecureNode')->willReturn(false);
		$this->openLocalEditorSetting = 'no';

		$data = $this->controller->token(self::FILE_ID)->getData();

		$this->assertFalse($data['canOpenLocally']);
	}

	/**
	 * The remote page is embedded by the initiator instance, so it has to post
	 * its messages to the initiator's origin, not to its own.
	 *
	 * @test
	 */
	public function remotePassesInitiatorOriginAsParentOrigin(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(self::FILE_ID);
		$file->method('getName')->willReturn('document.odt');

		$share = $this->createMock(IShare::class);
		$share->method('getPassword')->willReturn(null);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE);
		$share->method('getNode')->willReturn($file);
		$this->shareManager->method('getShareByToken')->with('share-token')->willReturn($share);

		$this->tokenManager->method('getUrlSrc')->willReturn('https://collabora.example.com/browser/dist/cool.html');
		$this->tokenManager->method('generateWopiToken')->willReturn($this->makeWopi('wopi-token-abc123', 1700000000));
		$this->federationService->method('getRemoteFileDetails')
			->with('https://initiator.example.com:8443/', 'remote-token')
			->willReturn(Wopi::fromParams(['editorUid' => 'alice', 'canwrite' => true]));

		$params = null;
		$this->initialStateService->expects($this->once())
			->method('provideDocument')
			->willReturnCallback(function (Wopi $wopi, array $documentParams) use (&$params): void {
				$params = $documentParams;
			});

		$this->controller->remote('share-token', 'https://initiator.example.com:8443/', 'remote-token');

		$this->assertSame('https://initiator.example.com:8443', $params['parentOrigin']);
	}

	/**
	 * @test
	 */
	public function tokenForPasswordShareRequiresCurrentPasswordHashInSession(): void {
		if (!is_callable([PublicAuth::class, 'isShareInSession'])) {
			$this->markTestSkipped('Server does not provide the static PublicAuth::isShareInSession');
		}

		$share = $this->createMock(IShare::class);
		$share->method('getId')->willReturn('7');
		$share->method('getToken')->willReturn('share-token');
		$share->method('getPassword')->willReturn('hash-current');
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$share->method('getNode')->willReturn($this->createMock(File::class));
		$this->shareManager->method('getShareByToken')->with('share-token')->willReturn($share);

		$this->session->method('get')->willReturnMap([
			['public_link_authenticated', ['7']],
			[PublicShareController::DAV_AUTHENTICATED_FRONTEND, json_encode(['share-token' => 'hash-other'])],
		]);

		$this->tokenManager->expects($this->never())->method('generateWopiToken');

		$response = $this->controller->token(self::FILE_ID, 'share-token');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}
}

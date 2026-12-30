<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Service;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Helper;
use OCA\Richdocuments\PermissionManager;
use OCA\Richdocuments\Service\RemoteLinkService;
use OCA\Richdocuments\Service\UserScopeService;
use OCA\Richdocuments\TokenManager;
use OCA\Richdocuments\WOPI\WopiSrc;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotPermittedException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IURLGenerator;
use OCP\Share\IAttributes;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RemoteLinkServiceTest extends TestCase {
	private const BASE = 'https://cloud.example';

	private AppConfig&MockObject $appConfig;
	private IRootFolder&MockObject $rootFolder;
	private IUserFolder&MockObject $userFolder;
	private TokenManager&MockObject $tokenManager;
	private PermissionManager&MockObject $permissionManager;
	private Helper&MockObject $helper;
	private WopiSrc&MockObject $wopiSrc;
	private IClientService&MockObject $clientService;
	private RemoteLinkService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(AppConfig::class);
		$this->appConfig->method('getNextcloudUrl')->willReturn('');
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($this->userFolder);
		$this->tokenManager = $this->createMock(TokenManager::class);
		$this->permissionManager = $this->createMock(PermissionManager::class);
		$this->helper = $this->createMock(Helper::class);
		$this->wopiSrc = $this->createMock(WopiSrc::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->wopiSrc->method('forFile')->willReturnCallback(
			fn (int $fileId, ?string $base) => $base . '/index.php/apps/richdocuments/wopi/files/' . $fileId . '_instanceid'
		);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(fn (string $url) => self::BASE . $url);

		$this->service = new RemoteLinkService(
			$this->appConfig,
			$this->rootFolder,
			$urlGenerator,
			$this->tokenManager,
			$this->permissionManager,
			$this->createMock(UserScopeService::class),
			$this->helper,
			$this->wopiSrc,
			$this->clientService,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function makeFile(int $id, string $name = 'Quarter.odp', bool $readable = true, string $mimeType = 'application/vnd.oasis.opendocument.presentation'): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getName')->willReturn($name);
		$file->method('getMTime')->willReturn(1766000000);
		$file->method('getMimeType')->willReturn($mimeType);
		$file->method('isReadable')->willReturn($readable);
		return $file;
	}

	private function makeToken(string $token): Wopi {
		$wopi = new Wopi();
		$wopi->setToken($token);
		return $wopi;
	}

	/**
	 * The persistent link of a file is its internal link, the one the sharing sidebar offers.
	 */
	public function testPersistentLinkIsTheInternalLink(): void {
		$this->assertSame(self::BASE . '/index.php/f/42', $this->service->getPersistentLink($this->makeFile(42)));
	}

	public static function persistentLinkProvider(): array {
		return [
			'internal link' => ['https://cloud.example/index.php/f/42', 42],
			'short internal link' => ['https://cloud.example/f/42', 42],
			'trailing slash and other case' => ['https://CLOUD.example/index.php/f/42/', 42],
			'other host' => ['https://other.example/index.php/f/42', null],
			'other port' => ['https://cloud.example:8443/index.php/f/42', null],
			'other web root' => ['https://cloud.example/school/index.php/f/42', null],
			'defaults' => ['DEFAULTS', null],
			'empty' => ['', null],
			'not a number' => ['https://cloud.example/index.php/f/abc', null],
			'other path' => ['https://cloud.example/apps/files/42', null],
			'files app path' => ['https://cloud.example/index.php/apps/files/files/42', null],
		];
	}

	/**
	 * Only an internal link of this instance names a file.
	 *
	 * @dataProvider persistentLinkProvider
	 */
	public function testParsePersistentLink(string $link, ?int $expected): void {
		$this->assertSame($expected, $this->service->parsePersistentLink($link));
	}

	/**
	 * The callback URL Collabora Online reaches the instance through is a host of this instance too.
	 */
	public function testParsePersistentLinkAcceptsTheCallbackHost(): void {
		$appConfig = $this->createMock(AppConfig::class);
		$appConfig->method('getNextcloudUrl')->willReturn('https://callback.example:8080/nextcloud');
		$service = new RemoteLinkService(
			$appConfig,
			$this->rootFolder,
			$this->createMock(IURLGenerator::class),
			$this->tokenManager,
			$this->permissionManager,
			$this->createMock(UserScopeService::class),
			$this->helper,
			$this->wopiSrc,
			$this->clientService,
			$this->createMock(LoggerInterface::class),
		);

		$this->assertSame(7, $service->parsePersistentLink('https://callback.example:8080/nextcloud/index.php/f/7'));
		$this->assertNull($service->parsePersistentLink('https://callback.example/nextcloud/index.php/f/7'));
		$this->assertNull($service->parsePersistentLink('https://callback.example:8080/index.php/f/7'));
	}

	public function testIsPresentation(): void {
		$this->assertTrue($this->service->isPresentation($this->makeFile(1)));
		$this->assertTrue($this->service->isPresentation($this->makeFile(1, 'a.pptx', true, 'application/vnd.openxmlformats-officedocument.presentationml.presentation')));
		$this->assertFalse($this->service->isPresentation($this->makeFile(1, 'a.odt', true, 'application/vnd.oasis.opendocument.text')));
	}

	public static function resolveRemoteLinksProvider(): array {
		return [
			'user who can write' => [[], '0', true],
			'read only' => [['canwrite' => false], '0', false],
			'guest' => [['tokenType' => Wopi::TOKEN_TYPE_GUEST, 'editorUid' => null], '0', false],
			'federated user' => [['tokenType' => Wopi::TOKEN_TYPE_REMOTE_USER], '0', false],
			'share link' => [['share' => 'share-token'], '0', false],
			'old version' => [[], '3', false],
			'direct editing' => [['direct' => true], '0', false],
		];
	}

	/**
	 * Only a logged in user of this instance who can change the current version of the document,
	 * opened from their own files outside direct editing, resolves remote links.
	 */
	#[DataProvider('resolveRemoteLinksProvider')]
	public function testCanResolveRemoteLinks(array $params, string $version, bool $expected): void {
		$wopi = Wopi::fromParams(array_merge([
			'tokenType' => Wopi::TOKEN_TYPE_USER,
			'editorUid' => 'alice',
			'share' => null,
			'canwrite' => true,
			'direct' => false,
		], $params));

		$this->assertSame($expected, $this->service->canResolveRemoteLinks($wopi, $version));
	}

	/**
	 * A share that forbids downloading keeps its content out of other documents.
	 */
	public function testResolveFileForUserRefusesShareWithoutDownload(): void {
		$file = $this->makeFile(2);
		$this->userFolder->method('getFirstNodeById')->with(2)->willReturn($file);

		$attributes = $this->createMock(IAttributes::class);
		$attributes->method('getAttribute')->with('permissions', 'download')->willReturn(false);
		$share = $this->createMock(IShare::class);
		$share->method('getAttributes')->willReturn($attributes);
		$this->helper->method('getShareFromNode')->willReturn($share);

		$this->expectException(NotPermittedException::class);
		$this->service->resolveFileForUser(2, 'alice');
	}

	/**
	 * A file shown with a watermark keeps its content out of other documents.
	 */
	public function testResolveFileForUserRefusesSecureView(): void {
		$file = $this->makeFile(2);
		$this->userFolder->method('getFirstNodeById')->with(2)->willReturn($file);
		$this->permissionManager->method('shouldWatermarkByNode')->willReturn(true);

		$this->expectException(NotPermittedException::class);
		$this->service->resolveFileForUser(2, 'alice');
	}

	/**
	 * The entry for a file names it to Collabora Online on the base of the open document, with a
	 * link token of the user.
	 */
	public function testBuildLinkEntryUsesALinkTokenOnTheGivenBase(): void {
		$file = $this->makeFile(2);
		$this->tokenManager->expects($this->once())
			->method('generateLinkToken')
			->with($file, 'alice')
			->willReturn($this->makeToken('token-2'));

		$entry = $this->service->buildLinkEntry($file, 'alice', 'https://cloud.example/index.php/f/2', 'https://proxy.example');

		$this->assertSame([
			'PersistentLink' => 'https://cloud.example/index.php/f/2',
			'WOPISrc' => 'https://proxy.example/index.php/apps/richdocuments/wopi/files/2_instanceid',
			'AccessToken' => 'token-2',
			'BaseFileName' => 'Quarter.odp',
			'LastModifiedTime' => Helper::toISO8601(1766000000),
		], $entry);
	}

	/**
	 * Every persistent link asked about gets an entry: the file with a token when the user can
	 * read it, otherwise a status. DEFAULTS gets none, no file is offered from the start.
	 */
	public function testResolveLinksAnswersEveryLinkAsked(): void {
		$found = $this->makeFile(2);
		$unreadable = $this->makeFile(4, 'Secret.odp', false);
		$text = $this->makeFile(6, 'Notes.odt', mimeType: 'application/vnd.oasis.opendocument.text');
		$this->userFolder->method('getFirstNodeById')->willReturnMap([
			[2, $found],
			[3, null],
			[4, $unreadable],
			[6, $text],
		]);
		$this->tokenManager->expects($this->once())->method('generateLinkToken')->willReturn($this->makeToken('token-2'));

		$wopi = new Wopi();
		$wopi->setEditorUid('alice');
		$openFile = $this->makeFile(1, 'Open.odp');

		$links = $this->service->resolveLinks($wopi, $openFile, [
			'https://cloud.example/index.php/f/2',
			'https://cloud.example/index.php/f/3',
			'https://cloud.example/index.php/f/1',
			'https://cloud.example/index.php/f/4',
			'https://cloud.example/index.php/f/6',
			'DEFAULTS',
			'https://other.example/index.php/f/5',
		], self::BASE);

		$this->assertSame([
			[
				'PersistentLink' => 'https://cloud.example/index.php/f/2',
				'WOPISrc' => 'https://cloud.example/index.php/apps/richdocuments/wopi/files/2_instanceid',
				'AccessToken' => 'token-2',
				'BaseFileName' => 'Quarter.odp',
				'LastModifiedTime' => Helper::toISO8601(1766000000),
			],
			['PersistentLink' => 'https://cloud.example/index.php/f/3', 'Status' => 404],
			['PersistentLink' => 'https://cloud.example/index.php/f/1', 'Status' => 403],
			['PersistentLink' => 'https://cloud.example/index.php/f/4', 'Status' => 403],
			['PersistentLink' => 'https://cloud.example/index.php/f/6', 'Status' => 403],
			['PersistentLink' => 'https://other.example/index.php/f/5', 'Status' => 404],
		], $links);
	}

	public function testDenyLinksAnswersEveryLinkWithDenied(): void {
		$this->assertSame([
			['PersistentLink' => 'https://cloud.example/index.php/f/2', 'Status' => 403],
		], $this->service->denyLinks(['https://cloud.example/index.php/f/2', 'DEFAULTS']));
	}

	/**
	 * Registering from the server posts the entries to the Collabora Online server with the
	 * access token of the open document, and answers with the status it gave.
	 */
	public function testRegisterLinksPostsTheEntriesWithTheAccessToken(): void {
		$this->appConfig->method('getCollaboraUrlInternal')->willReturn('https://office.example');
		$entries = [['PersistentLink' => self::BASE . '/index.php/f/2', 'AccessToken' => 'read-token']];

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(401);
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())
			->method('post')
			->with(
				'https://office.example/cool/links?WOPISrc=' . rawurlencode(self::BASE . WopiSrc::FILES_PATH . '1_instanceid'),
				$this->callback(fn (array $options) => $options['json'] === ['AccessToken' => 'doc-token', 'Links' => $entries]
					&& $options['http_errors'] === false),
			)
			->willReturn($response);
		$this->clientService->method('newClient')->willReturn($client);

		$status = $this->service->registerLinks(self::BASE . WopiSrc::FILES_PATH . '1_instanceid', 'doc-token', $entries);

		$this->assertSame(401, $status);
	}
}

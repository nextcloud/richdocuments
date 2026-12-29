<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Controller;

use OCA\Richdocuments\Controller\RemoteLinkController;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Db\WopiMapper;
use OCA\Richdocuments\Exceptions\UnknownTokenException;
use OCA\Richdocuments\Service\RemoteLinkService;
use OCA\Richdocuments\WOPI\WopiSrc;
use OCP\AppFramework\Http;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RemoteLinkControllerTest extends TestCase {
	private const BASE = 'https://cloud.example';
	private const WOPI_SRC = self::BASE . '/index.php/apps/richdocuments/wopi/files/1_instanceid';

	private RemoteLinkService&MockObject $remoteLinkService;
	private WopiMapper&MockObject $wopiMapper;
	private RemoteLinkController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->remoteLinkService = $this->createMock(RemoteLinkService::class);
		$this->wopiMapper = $this->createMock(WopiMapper::class);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')->willReturn(self::BASE . '/');

		$wopiSrc = $this->createMock(WopiSrc::class);
		$wopiSrc->method('baseUrl')->willReturn(self::BASE);
		$wopiSrc->method('baseUrlFromWopiSrc')->willReturnCallback(function (string $url): ?string {
			$position = strpos($url, WopiSrc::FILES_PATH);
			return $position === false || $position === 0 ? null : substr($url, 0, $position);
		});

		$this->controller = new RemoteLinkController(
			'richdocuments',
			$this->createMock(IRequest::class),
			'alice',
			$urlGenerator,
			$this->remoteLinkService,
			$wopiSrc,
			$this->wopiMapper,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function givenPresentation(int $id): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$this->remoteLinkService->method('resolveFileForUser')->with($id, 'alice')->willReturn($file);
		$this->remoteLinkService->method('isPresentation')->willReturn(true);
		return $file;
	}

	/**
	 * The entries name the picked files on the base of the open document.
	 */
	public function testCreateAnswersOneEntryPerPickedFile(): void {
		$file = $this->givenPresentation(2);
		$this->remoteLinkService->method('getPersistentLink')->willReturn(self::BASE . '/index.php/f/2');
		$entry = ['PersistentLink' => self::BASE . '/index.php/f/2', 'AccessToken' => 'token'];
		$this->remoteLinkService->expects($this->once())
			->method('buildLinkEntry')
			->with($file, 'alice', self::BASE . '/index.php/f/2', self::BASE)
			->willReturn($entry);

		$response = $this->controller->create(self::WOPI_SRC, [2]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['links' => [$entry]], $response->getData());
	}

	/**
	 * When the user locates a source the document already names, the entry keeps that link.
	 */
	public function testCreateKeepsTheGivenPersistentLink(): void {
		$file = $this->givenPresentation(2);
		$this->remoteLinkService->expects($this->once())
			->method('buildLinkEntry')
			->with($file, 'alice', 'https://cloud.example/index.php/f/9', self::BASE)
			->willReturn([]);

		$response = $this->controller->create(self::WOPI_SRC, [2], 'https://cloud.example/index.php/f/9');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testCreateExpectsOneFileWhenLocatingASource(): void {
		$this->remoteLinkService->expects($this->never())->method('buildLinkEntry');

		$response = $this->controller->create(self::WOPI_SRC, [2, 3], 'https://cloud.example/index.php/f/9');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	/**
	 * Only a WOPISrc of this instance gives the base URL of the entries.
	 */
	public function testCreateRejectsAForeignWopiSrc(): void {
		$this->remoteLinkService->expects($this->never())->method('buildLinkEntry');

		$response = $this->controller->create('https://evil.example/index.php/apps/richdocuments/wopi/files/1_instanceid', [2]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testCreateRejectsAFileThatIsNoPresentation(): void {
		$file = $this->createMock(File::class);
		$this->remoteLinkService->method('resolveFileForUser')->willReturn($file);
		$this->remoteLinkService->method('isPresentation')->willReturn(false);
		$this->remoteLinkService->expects($this->never())->method('buildLinkEntry');

		$response = $this->controller->create(self::WOPI_SRC, [2]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testCreateReportsAMissingFile(): void {
		$this->remoteLinkService->method('resolveFileForUser')->willThrowException(new NotFoundException());

		$response = $this->controller->create(self::WOPI_SRC, [2]);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['fileId' => 2], $response->getData());
	}

	private function givenToken(string $token, string $editorUid = 'alice', int $fileId = 1, bool $canResolve = true): void {
		$wopi = new Wopi();
		$wopi->setEditorUid($editorUid);
		$wopi->setFileid($fileId);
		$wopi->setVersion('0');
		$this->wopiMapper->method('getWopiForToken')->with($token)->willReturn($wopi);
		$this->remoteLinkService->method('canResolveRemoteLinks')->with($wopi, '0')->willReturn($canResolve);
	}

	/**
	 * With the access token of the open document, the entries reach Collabora Online from the
	 * server, and the answer says so.
	 */
	public function testCreateRegistersFromTheServerWithTheAccessToken(): void {
		$this->givenToken('doc-token');
		$this->givenPresentation(2);
		$this->remoteLinkService->method('getPersistentLink')->willReturn(self::BASE . '/index.php/f/2');
		$entry = ['PersistentLink' => self::BASE . '/index.php/f/2', 'AccessToken' => 'token'];
		$this->remoteLinkService->method('buildLinkEntry')->willReturn($entry);
		$this->remoteLinkService->expects($this->once())
			->method('registerLinks')
			->with(self::WOPI_SRC, 'doc-token', [$entry])
			->willReturn(Http::STATUS_OK);

		$response = $this->controller->create(self::WOPI_SRC, [2], null, 'doc-token');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['links' => [$entry], 'registered' => true], $response->getData());
	}

	/**
	 * A refusal of Collabora Online is passed on with its status.
	 */
	public function testCreateReportsARefusedRegistration(): void {
		$this->givenToken('doc-token');
		$this->givenPresentation(2);
		$this->remoteLinkService->method('buildLinkEntry')->willReturn([]);
		$this->remoteLinkService->method('registerLinks')->willReturn(Http::STATUS_UNAUTHORIZED);

		$response = $this->controller->create(self::WOPI_SRC, [2], null, 'doc-token');

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getData()['status']);
	}

	/**
	 * Only a token of the current user for the named document registers from the server.
	 */
	public function testCreateRefusesATokenOfAnotherUser(): void {
		$this->givenToken('doc-token', 'bob');
		$this->remoteLinkService->expects($this->never())->method('buildLinkEntry');

		$response = $this->controller->create(self::WOPI_SRC, [2], null, 'doc-token');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testCreateRefusesATokenOfAnotherDocument(): void {
		$this->givenToken('doc-token', 'alice', 7);
		$this->remoteLinkService->expects($this->never())->method('buildLinkEntry');

		$response = $this->controller->create(self::WOPI_SRC, [2], null, 'doc-token');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * A token of a session that cannot resolve links does not register from the server, even
	 * for the current user and document.
	 */
	public function testCreateRefusesATokenThatCannotResolveLinks(): void {
		$this->givenToken('doc-token', canResolve: false);
		$this->givenPresentation(2);
		$this->remoteLinkService->expects($this->never())->method('buildLinkEntry');
		$this->remoteLinkService->expects($this->never())->method('registerLinks');

		$response = $this->controller->create(self::WOPI_SRC, [2], null, 'doc-token');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testCreateRefusesAnUnknownToken(): void {
		$this->wopiMapper->method('getWopiForToken')->willThrowException(new UnknownTokenException('unknown'));
		$this->remoteLinkService->expects($this->never())->method('buildLinkEntry');

		$response = $this->controller->create(self::WOPI_SRC, [2], null, 'doc-token');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}
}

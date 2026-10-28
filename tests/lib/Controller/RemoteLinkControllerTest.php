<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Controller;

use OCA\Richdocuments\Controller\RemoteLinkController;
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
	private RemoteLinkController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->remoteLinkService = $this->createMock(RemoteLinkService::class);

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
}

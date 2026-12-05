<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Controller;

use OCA\Richdocuments\Controller\DocumentAPIController;
use OCA\Richdocuments\Service\SecureViewService;
use OCA\Richdocuments\TemplateManager;
use OCP\AppFramework\Http;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Lock\ILockManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DocumentAPIControllerTest extends TestCase {
	private const FILE_ID = 42;
	private const USER_ID = 'user1';

	private DocumentAPIController $controller;
	private IRootFolder $rootFolder;
	private ILockManager $lockManager;
	private SecureViewService $secureViewService;

	public function setUp(): void {
		parent::setUp();

		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->lockManager = $this->createMock(ILockManager::class);
		$this->secureViewService = $this->createMock(SecureViewService::class);

		$this->controller = new DocumentAPIController(
			$this->createMock(IRequest::class),
			$this->rootFolder,
			$this->createMock(IShareManager::class),
			$this->createMock(TemplateManager::class),
			$this->createMock(IL10N::class),
			$this->createMock(LoggerInterface::class),
			$this->lockManager,
			$this->createMock(ISession::class),
			self::USER_ID,
			$this->secureViewService,
		);
	}

	private function expectFile(): File {
		$file = $this->createMock(File::class);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with(self::FILE_ID)->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);

		return $file;
	}

	/**
	 * The endpoint releases the editing lock so the desktop client can take the
	 * file over. For a Secure View file that handover must not happen at all, so
	 * the request is refused before the lock is touched.
	 *
	 * @test
	 */
	public function openLocalIsForbiddenForSecureViewFiles(): void {
		$this->expectFile();
		$this->secureViewService->method('shouldSecureNode')->willReturn(true);

		$response = $this->controller->openLocal(self::FILE_ID);

		$this->assertEquals(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * @test
	 */
	public function openLocalUnlocksRegularFiles(): void {
		$this->expectFile();
		$this->secureViewService->method('shouldSecureNode')->willReturn(false);
		$this->lockManager->expects($this->once())->method('unlock');

		$response = $this->controller->openLocal(self::FILE_ID);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
	}
}

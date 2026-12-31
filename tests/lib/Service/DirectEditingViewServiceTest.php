<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Service;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Capabilities;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Service\DirectEditingViewService;
use OCA\Richdocuments\Service\FederationService;
use OCA\Richdocuments\Service\InitialStateService;
use OCA\Richdocuments\TemplateManager;
use OCA\Richdocuments\TokenManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DirectEditingViewServiceTest extends TestCase {
	private const int FILE_ID = 42;
	private const string USER_ID = 'user1';

	/**
	 * The template path treats a missing editor as a guest, so a direct-editing
	 * user opening a file with a pending template source must be passed as the
	 * editor.
	 */
	#[Test]
	public function renderPassesUserAsEditorForTemplateSource(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(self::FILE_ID);
		$file->method('getName')->willReturn('document.odt');
		$file->method('getPath')->willReturn('/' . self::USER_ID . '/files/document.odt');

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getRelativePath')->willReturn('/document.odt');
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);

		$templateManager = $this->createMock(TemplateManager::class);
		$templateManager->method('getTemplateSource')->with(self::FILE_ID)->willReturn($this->createStub(File::class));

		$federationService = $this->createMock(FederationService::class);
		$federationService->method('getRemoteRedirectURL')->willReturn(null);

		$tokenManager = $this->createMock(TokenManager::class);
		$tokenManager->expects($this->never())->method('generateWopiToken');
		$args = null;
		$tokenManager->expects($this->once())
			->method('generateWopiTokenForTemplate')
			->willReturnCallback(function (...$callArgs) use (&$args): Wopi {
				$args = $callArgs;
				return Wopi::fromParams(['fileid' => self::FILE_ID, 'token' => 'wopi-token-abc123', 'expiry' => 1700000000]);
			});

		$service = new DirectEditingViewService(
			$rootFolder,
			$tokenManager,
			$templateManager,
			$federationService,
			$this->createStub(InitialStateService::class),
			$this->createStub(Capabilities::class),
			$this->createStub(IConfig::class),
			$this->createStub(AppConfig::class),
			$this->createStub(IEventDispatcher::class),
			$this->createStub(LoggerInterface::class),
		);

		$service->render($file, self::USER_ID);

		$this->assertSame(self::USER_ID, $args[2] ?? null, 'owner');
		$this->assertSame(self::USER_ID, $args[6] ?? null, 'editor');
	}
}

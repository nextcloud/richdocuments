<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Controller;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Controller\DirectViewController;
use OCA\Richdocuments\Db\Direct;
use OCA\Richdocuments\Db\DirectMapper;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Service\FederationService;
use OCA\Richdocuments\Service\InitialStateService;
use OCA\Richdocuments\Service\UserScopeService;
use OCA\Richdocuments\TemplateManager;
use OCA\Richdocuments\TokenManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IRequest;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DirectViewControllerTest extends TestCase {
	private const FILE_ID = 42;
	private const TEMPLATE_ID = 7;
	private const USER_ID = 'user1';

	/**
	 * The template path treats a missing editor as a guest, so a direct-editing
	 * user creating a file from a template must be passed as the editor.
	 *
	 * @test
	 */
	public function showPassesUserAsEditorForTemplate(): void {
		$direct = Direct::fromParams([
			'token' => 'direct-token-abc123',
			'uid' => self::USER_ID,
			'fileid' => self::FILE_ID,
			'templateId' => self::TEMPLATE_ID,
		]);
		$directMapper = $this->createMock(DirectMapper::class);
		$directMapper->method('getByToken')->with('direct-token-abc123')->willReturn($direct);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(self::FILE_ID);
		$file->method('getPath')->willReturn('/' . self::USER_ID . '/files/document.odt');
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getFirstNodeById')->with(self::FILE_ID)->willReturn($file);
		$userFolder->method('getRelativePath')->willReturn('/document.odt');
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);

		$templateManager = $this->createMock(TemplateManager::class);
		$templateManager->method('get')->with(self::TEMPLATE_ID)->willReturn($this->createMock(File::class));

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

		$controller = new DirectViewController(
			'richdocuments',
			$this->createMock(IRequest::class),
			$this->createMock(IShareManager::class),
			$rootFolder,
			$tokenManager,
			$directMapper,
			$this->createMock(UserScopeService::class),
			$this->createMock(InitialStateService::class),
			$this->createMock(IConfig::class),
			$this->createMock(AppConfig::class),
			$templateManager,
			$federationService,
			$this->createMock(LoggerInterface::class),
		);

		$controller->show('direct-token-abc123');

		$this->assertSame(self::USER_ID, $args[2] ?? null, 'owner');
		$this->assertSame(self::USER_ID, $args[6] ?? null, 'editor');
	}
}

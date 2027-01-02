<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Db\WopiMapper;
use OCA\Richdocuments\Helper;
use OCA\Richdocuments\PermissionManager;
use OCA\Richdocuments\TokenManager;
use OCA\Richdocuments\WOPI\Parser;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TokenManagerTest extends TestCase {
	private const int TEMPLATE_ID = 7;
	private const int TARGET_FILE_ID = 42;
	private const string OWNER = 'owner1';

	private IRootFolder $rootFolder;
	private IL10N $l10n;
	private PermissionManager $permissionManager;
	private WopiMapper $wopiMapper;
	private Helper $helper;
	private TokenManager $tokenManager;

	protected function setUp(): void {
		parent::setUp();

		$target = $this->createMock(File::class);
		$target->method('getId')->willReturn(self::TARGET_FILE_ID);
		$target->method('isReadable')->willReturn(true);
		$target->method('isUpdateable')->willReturn(true);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with(self::TARGET_FILE_ID)->willReturn($target);

		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->rootFolder->method('getUserFolder')->with(self::OWNER)->willReturn($userFolder);

		$this->permissionManager = $this->createMock(PermissionManager::class);
		$this->permissionManager->method('userCanEdit')->willReturn(true);

		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(fn (string $text, string|array $params = []): string => vsprintf($text, (array)$params));

		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->helper = $this->createMock(Helper::class);

		$this->tokenManager = $this->makeTokenManager($this->wopiMapper);
	}

	private function makeTokenManager(WopiMapper $wopiMapper): TokenManager {
		return new TokenManager(
			$this->rootFolder,
			$this->createStub(IManager::class),
			$this->createStub(IURLGenerator::class),
			$this->createStub(Parser::class),
			null,
			$wopiMapper,
			$this->l10n,
			$this->helper,
			$this->permissionManager,
			$this->createStub(IEventDispatcher::class),
			$this->createStub(LoggerInterface::class),
		);
	}

	private function makeTemplate(): File {
		$template = $this->createMock(File::class);
		$template->method('getId')->willReturn(self::TEMPLATE_ID);
		return $template;
	}

	/**
	 * Run generateWopiTokenForTemplate() and return the arguments it handed to
	 * WopiMapper::generateFileToken().
	 */
	private function templateTokenArgs(bool $isGuest, ?string $editor): array {
		$args = null;
		$this->wopiMapper->expects($this->once())
			->method('generateFileToken')
			->willReturnCallback(function (...$callArgs) use (&$args): Wopi {
				$args = $callArgs;
				return new Wopi();
			});

		$this->tokenManager->generateWopiTokenForTemplate($this->makeTemplate(), self::TARGET_FILE_ID, self::OWNER, $isGuest, false, null, $editor);

		return $args;
	}

	/**
	 * A guest's display name feeds the avatar URL and activity attribution, so
	 * it must never be empty.
	 */
	#[Test]
	public function templateTokenForGuestCarriesGuestName(): void {
		$this->helper->method('getGuestNameFromCookie')->willReturn(null);

		[, , $editor, , , , $guestName, , , $templateId] = $this->templateTokenArgs(true, null);

		$this->assertNull($editor);
		$this->assertSame('Anonymous guest', $guestName);
		$this->assertSame(self::TEMPLATE_ID, $templateId);
	}

	#[Test]
	public function templateTokenForGuestUsesNameFromCookie(): void {
		$this->helper->method('getGuestNameFromCookie')->willReturn('Alice');

		[, , , , , , $guestName] = $this->templateTokenArgs(true, null);

		$this->assertSame('Alice (Guest)', $guestName);
	}

	#[Test]
	public function templateTokenForUserHasNoGuestName(): void {
		$this->helper->expects($this->never())->method('getGuestNameFromCookie');

		[, , $editor, , , , $guestName] = $this->templateTokenArgs(false, 'user1');

		$this->assertSame('user1', $editor);
		$this->assertNull($guestName);
	}

	/**
	 * A WopiMapper that builds real Wopi entities (the token type is derived
	 * there, from the guest name) without touching the database.
	 */
	private function makeInsertlessWopiMapper(): WopiMapper {
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn('token');
		$wopiMapper = $this->getMockBuilder(WopiMapper::class)
			->setConstructorArgs([
				$this->createStub(IDBConnection::class),
				$random,
				$this->createStub(LoggerInterface::class),
				$this->createStub(ITimeFactory::class),
				$this->createStub(AppConfig::class),
			])
			->onlyMethods(['insert'])
			->getMock();
		$wopiMapper->method('insert')->willReturnArgument(0);
		return $wopiMapper;
	}

	public static function noEditorProvider(): array {
		return [
			'flagged as guest' => [true, null],
			'not flagged' => [false, null],
			'empty editor' => [false, ''],
		];
	}

	/**
	 * Without an editor the token is a guest's, whether or not the caller
	 * flagged it: never a user token for the owner.
	 */
	#[Test]
	#[DataProvider('noEditorProvider')]
	public function templateTokenWithoutEditorIsGuestToken(bool $isGuest, ?string $editor): void {
		$this->helper->method('getGuestNameFromCookie')->willReturn(null);

		$wopi = $this->makeTokenManager($this->makeInsertlessWopiMapper())
			->generateWopiTokenForTemplate($this->makeTemplate(), self::TARGET_FILE_ID, self::OWNER, $isGuest, editoruid: $editor);

		$this->assertSame(Wopi::TOKEN_TYPE_GUEST, $wopi->getTokenType());
		$this->assertNull($wopi->getEditorUid());
		$this->assertSame('Anonymous guest', $wopi->getGuestDisplayname());
		$this->assertSame(self::OWNER, $wopi->getOwnerUid());
		$this->assertSame(self::TEMPLATE_ID, $wopi->getTemplateId());
	}

	public static function editorProvider(): array {
		return [
			'user' => ['user1'],
			'user id "0"' => ['0'],
		];
	}

	#[Test]
	#[DataProvider('editorProvider')]
	public function templateTokenWithEditorIsUserToken(string $editor): void {
		$wopi = $this->makeTokenManager($this->makeInsertlessWopiMapper())
			->generateWopiTokenForTemplate($this->makeTemplate(), self::TARGET_FILE_ID, self::OWNER, false, editoruid: $editor);

		$this->assertSame(Wopi::TOKEN_TYPE_USER, $wopi->getTokenType());
		$this->assertSame($editor, $wopi->getEditorUid());
		$this->assertNull($wopi->getGuestDisplayname());
	}
}

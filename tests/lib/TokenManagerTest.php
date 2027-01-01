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
use OCP\Files\Node;
use OCP\Files\NotPermittedException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Security\ISecureRandom;
use OCP\Share\IAttributes;
use OCP\Share\IManager;
use OCP\Share\IShare;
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

	private function makeTokenManager(WopiMapper $wopiMapper, ?IEventDispatcher $eventDispatcher = null): TokenManager {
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
			$eventDispatcher ?? $this->createStub(IEventDispatcher::class),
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
	 *
	 * @test
	 */
	public function templateTokenForGuestCarriesGuestName(): void {
		$this->helper->method('getGuestNameFromCookie')->willReturn(null);

		[, , $editor, , , , $guestName, , , $templateId] = $this->templateTokenArgs(true, null);

		$this->assertNull($editor);
		$this->assertSame('Anonymous guest', $guestName);
		$this->assertSame(self::TEMPLATE_ID, $templateId);
	}

	/**
	 * @test
	 */
	public function templateTokenForGuestUsesNameFromCookie(): void {
		$this->helper->method('getGuestNameFromCookie')->willReturn('Alice');

		[, , , , , , $guestName] = $this->templateTokenArgs(true, null);

		$this->assertSame('Alice (Guest)', $guestName);
	}

	/**
	 * @test
	 */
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
	 *
	 * @test
	 * @dataProvider noEditorProvider
	 */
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

	/**
	 * @test
	 * @dataProvider editorProvider
	 */
	public function templateTokenWithEditorIsUserToken(string $editor): void {
		$wopi = $this->makeTokenManager($this->makeInsertlessWopiMapper())
			->generateWopiTokenForTemplate($this->makeTemplate(), self::TARGET_FILE_ID, self::OWNER, false, editoruid: $editor);

		$this->assertSame(Wopi::TOKEN_TYPE_USER, $wopi->getTokenType());
		$this->assertSame($editor, $wopi->getEditorUid());
		$this->assertNull($wopi->getGuestDisplayname());
	}

	/**
	 * A file owned by bob that alice reaches through the given nodes, all of them when none are
	 * given.
	 *
	 * @param Node[] $nodes
	 */
	private function givenLinkedFile(array $nodes = []): File {
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('bob');
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(2);
		$file->method('getOwner')->willReturn($owner);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')->with(2)->willReturn($nodes ?: [$file]);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		return $file;
	}

	/**
	 * A link token lets Collabora Online read a linked file for the user, and creating it does not
	 * count as reading the file.
	 */
	#[Test]
	public function linkTokenIsAReadOnlyLinkTokenOfTheUser(): void {
		$file = $this->givenLinkedFile();
		$this->permissionManager->method('isEnabledForUser')->willReturn(true);
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->never())->method('dispatchTyped');

		$wopi = $this->makeTokenManager($this->makeInsertlessWopiMapper(), $eventDispatcher)
			->generateLinkToken($file, 'alice');

		$this->assertSame(Wopi::TOKEN_TYPE_LINK, $wopi->getTokenType());
		$this->assertFalse($wopi->getCanwrite());
		$this->assertFalse($wopi->getHideDownload());
		$this->assertSame('alice', $wopi->getEditorUid());
		$this->assertSame('bob', $wopi->getOwnerUid());
		$this->assertSame('0', $wopi->getVersion());
	}

	/**
	 * One share of the file that forbids downloading is enough to hide the download.
	 */
	#[Test]
	public function linkTokenHidesDownloadWhenAnyShareForbidsIt(): void {
		$allowed = $this->createMock(Node::class);
		$forbidden = $this->createMock(Node::class);
		$file = $this->givenLinkedFile([$allowed, $forbidden]);
		$this->permissionManager->method('isEnabledForUser')->willReturn(true);

		$attributes = $this->createMock(IAttributes::class);
		$attributes->method('getAttribute')->with('permissions', 'download')->willReturn(false);
		$share = $this->createMock(IShare::class);
		$share->method('getAttributes')->willReturn($attributes);
		$this->helper->method('getShareFromNode')->willReturnMap([
			[$allowed, null],
			[$forbidden, $share],
		]);

		$wopi = $this->makeTokenManager($this->makeInsertlessWopiMapper())
			->generateLinkToken($file, 'alice');

		$this->assertTrue($wopi->getHideDownload());
	}

	#[Test]
	public function linkTokenIsRefusedWhenNeitherUserNorOwnerMayUseTheApp(): void {
		$file = $this->givenLinkedFile();
		$this->permissionManager->method('isEnabledForUser')->willReturn(false);
		$this->wopiMapper->expects($this->never())->method('generateFileToken');

		$this->expectException(NotPermittedException::class);
		$this->makeTokenManager($this->wopiMapper)->generateLinkToken($file, 'alice');
	}
}

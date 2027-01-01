<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Tests\Listener;

use OCA\Richdocuments\Listener\ViewerListener;
use OCA\Richdocuments\PermissionManager;
use OCA\Richdocuments\Service\InitialStateService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ViewerListenerTest extends TestCase {
	public static function pages(): array {
		return [
			'files, also as a public share' => ['files', 'alice', true, true],
			'activity' => ['activity', 'alice', true, true],
			'bookmarks, with archived documents' => ['bookmarks', 'alice', true, true],
			'photos, with comments in the sidebar' => ['photos', 'alice', true, true],
			'maps, with comments in the sidebar' => ['maps', 'alice', true, true],
			'announcement center, with comments in the sidebar' => ['announcementcenter', 'alice', true, true],
			'forms, with comments in the sidebar' => ['forms', 'alice', true, true],
			'forum, with a smart picker in its editor' => ['forum', 'alice', true, true],
			'dashboard' => ['dashboard', 'alice', true, false],
			'settings' => ['settings', 'alice', true, false],
			'app that loads link previews for itself' => ['spreed', 'alice', true, false],
			'guest' => ['files', null, true, false],
			'user without access to Office' => ['files', 'alice', false, false],
		];
	}

	#[DataProvider('pages')]
	public function testLoadsReferencesOnlyWhereNeeded(string $app, ?string $userId, bool $enabled, bool $expected): void {
		$permissionManager = $this->createMock(PermissionManager::class);
		$permissionManager->method('isEnabledForUser')->willReturn($enabled);
		$initialState = $this->createMock(InitialStateService::class);
		$initialState->expects($userId !== null && $enabled ? $this->once() : $this->never())
			->method('provideCapabilities');
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($expected ? $this->once() : $this->never())
			->method('dispatchTyped')
			->with($this->isInstanceOf(RenderReferenceEvent::class));

		$listener = new ViewerListener($permissionManager, $initialState, $eventDispatcher, $userId);
		$listener->handle(new BeforeTemplateRenderedEvent(true, new TemplateResponse($app, 'index')));
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Listener;

use OCA\Richdocuments\AppInfo\Application;
use OCA\Richdocuments\PermissionManager;
use OCA\Richdocuments\Service\InitialStateService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/** @template-implements IEventListener<Event|BeforeTemplateRenderedEvent> */
readonly class ViewerListener implements IEventListener {
	/**
	 * Pages that need the reference providers of all apps, but do not load them
	 * for themselves: Files, Activity and Bookmarks for the smart picker of an open
	 * document, Forum for the one in its editor, Photos, Maps, Announcement Center
	 * and Forms for the comments in the sidebar
	 */
	private const APPS_NEEDING_REFERENCES = ['files', 'activity', 'bookmarks', 'photos', 'maps', 'announcementcenter', 'forms', 'forum'];

	public function __construct(
		private PermissionManager $permissionManager,
		private InitialStateService $initialStateService,
		private IEventDispatcher $eventDispatcher,
		private ?string $userId,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof BeforeTemplateRenderedEvent
			|| $event->getResponse()->getRenderAs() === TemplateResponse::RENDER_AS_ERROR) {
			return;
		}
		if ($this->permissionManager->isEnabledForUser() && $this->userId !== null) {
			$this->initialStateService->provideCapabilities();
			Util::addInitScript(Application::APPNAME, Application::APPNAME . '-init-viewer');
			Util::addScript(Application::APPNAME, Application::APPNAME . '-viewer');
			if (in_array($event->getResponse()->getApp(), self::APPS_NEEDING_REFERENCES, true)) {
				$this->eventDispatcher->dispatchTyped(new RenderReferenceEvent());
			}
		}
	}
}

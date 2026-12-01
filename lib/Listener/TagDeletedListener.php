<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Listener;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Service\AuditService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\SystemTag\Events\TagDeletedEvent;

/** @template-implements IEventListener<Event|TagDeletedEvent> */
final readonly class TagDeletedListener implements IEventListener {

	public function __construct(
		private AppConfig $appConfig,
		private AuditService $auditService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof TagDeletedEvent) {
			return;
		}

		$tagId = $event->getTag()->getId();
		$changedKeys = [];

		foreach (AppConfig::SECURE_VIEW_TAG_KEYS as $key) {
			$tagIds = $this->appConfig->getAppValueArray($key);
			$remaining = array_values(array_diff($tagIds, [$tagId]));
			if ($remaining === $tagIds) {
				continue;
			}
			$this->appConfig->setAppValue($key, implode(',', $remaining));
			$changedKeys[] = $key;
		}

		// Dropping a tag from these lists relaxes secure view, which the tag deletion itself does
		// not record.
		if ($changedKeys !== []) {
			$this->auditService->log(
				'richdocuments.secure_view_tags.updated',
				'Collabora secure view tag lists "%s" were updated after tag "%s" was deleted',
				[
					'keys' => implode(', ', $changedKeys),
					'tagId' => $tagId,
				],
			);
		}
	}
}

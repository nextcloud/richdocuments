<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Service;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Emits the admin audit log entries of this app.
 *
 * Messages are plain English and never translated: the audit log is parsed by administrators and
 * must not read differently depending on who triggered the action. Placeholders are interpolated
 * positionally from $parameters, so their order has to match the message.
 */
class AuditService {
	public function __construct(
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	/**
	 * Record a completed action. Only call this once the write it describes has succeeded.
	 *
	 * Parameters never carry a secret: callers pass configuration key names, file names and user
	 * ids, never the values behind them. That is why the entries are not obfuscated, which would
	 * drop the parameters from the log entirely.
	 *
	 * @param string $operation Stable identifier in the form `richdocuments.<entity>.<action>`.
	 * @param string $message Untranslated message using "%s" placeholders.
	 * @param array<string, string|int> $parameters Named parameters, in the order of the placeholders.
	 */
	public function log(string $operation, string $message, array $parameters = []): void {
		$this->eventDispatcher->dispatchTyped(
			new CriticalActionPerformedEvent($message, $parameters, false, $operation)
		);
	}
}

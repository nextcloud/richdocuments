<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\WOPI;

use OCA\Richdocuments\AppConfig;
use OCP\IConfig;
use OCP\IURLGenerator;

/**
 * Builds the WOPISrc URLs under which Collabora Online reaches the files of this instance.
 */
class WopiSrc {
	public const FILES_PATH = '/index.php/apps/richdocuments/wopi/files/';
	public const TEMPLATE_PATH = '/index.php/apps/richdocuments/wopi/template/';

	public function __construct(
		private AppConfig $appConfig,
		private IURLGenerator $urlGenerator,
		private IConfig $config,
	) {
	}

	/**
	 * The base URL of this instance as Collabora Online reaches it: the configured callback
	 * URL, or the absolute URL of the instance without a trailing slash.
	 */
	public function baseUrl(): string {
		return $this->appConfig->getNextcloudUrl() ?: trim($this->urlGenerator->getAbsoluteURL(''), '/');
	}

	/**
	 * The part of a WOPI file URL in front of the files path, or null when the URL has no
	 * files path.
	 */
	public function baseUrlFromWopiSrc(string $wopiSrc): ?string {
		$position = strpos($wopiSrc, self::FILES_PATH);
		if ($position === false || $position === 0) {
			return null;
		}
		return substr($wopiSrc, 0, $position);
	}

	/**
	 * The WOPISrc of a file, without an access token. The base defaults to baseUrl().
	 */
	public function forFile(int $fileId, ?string $base = null): string {
		return ($base ?? $this->baseUrl()) . self::FILES_PATH . $fileId . '_' . $this->config->getSystemValue('instanceid');
	}

	/**
	 * The URL of a template file, without an access token.
	 */
	public function forTemplate(int $templateId): string {
		return $this->baseUrl() . self::TEMPLATE_PATH . $templateId;
	}
}

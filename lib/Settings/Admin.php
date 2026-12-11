<?php

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Settings;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Service\CapabilitiesService;
use OCA\Richdocuments\Service\DemoService;
use OCA\Richdocuments\Service\FontService;
use OCA\Richdocuments\Service\InitialStateService;
use OCA\Richdocuments\TemplateManager;
use OCA\Richdocuments\TokenManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\Settings\ISettings;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;

class Admin implements ISettings {
	public function __construct(
		private readonly IConfig $config,
		private readonly AppConfig $appConfig,
		private readonly TemplateManager $manager,
		private readonly CapabilitiesService $capabilitiesService,
		private readonly DemoService $demoService,
		private readonly FontService $fontService,
		private readonly InitialStateService $initialStateService,
		private readonly TokenManager $tokenManager,
		private readonly ISystemTagManager $systemTagManager,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		$this->initialStateService->provideCapabilities();
		$this->initialStateService->provideAdminSettings();
		$systemTags = $this->systemTagManager->getAllTags();

		return new TemplateResponse(
			'richdocuments',
			'admin',
			[
				'settings' => [
					'wopi_url' => $this->appConfig->getCollaboraUrlInternal(),
					'public_wopi_url' => $this->appConfig->getCollaboraUrlPublic(),
					'wopi_callback_url' => $this->appConfig->getNextcloudUrl(),
					'wopi_allowlist' => $this->config->getAppValue('richdocuments', 'wopi_allowlist'),
					'edit_groups' => $this->config->getAppValue('richdocuments', 'edit_groups'),
					'use_groups' => $this->config->getAppValue('richdocuments', 'use_groups'),
					'doc_format' => $this->config->getAppValue('richdocuments', 'doc_format', 'ooxml'),
					'external_apps' => $this->config->getAppValue('richdocuments', 'external_apps'),
					'canonical_webroot' => $this->config->getAppValue('richdocuments', 'canonical_webroot'),
					'disable_certificate_verification' => $this->config->getAppValue('richdocuments', 'disable_certificate_verification', '') === 'yes',
					'settings' => $this->getAppSettingsWithExistingTags($systemTags),
					'system_tags' => $this->serializeSystemTags($systemTags),
					'demo_servers' => $this->demoService->fetchDemoServers(),
					'web_server' => strtolower($_SERVER['SERVER_SOFTWARE']),
					'os_family' => PHP_VERSION_ID >= 70200 ? PHP_OS_FAMILY : PHP_OS,
					'platform' => php_uname('m'),
					'is_snap' => getenv('SNAP') !== false && getenv('SNAP_NAME') !== false,
					'fonts' => $this->fontService->getFontFileNames(),
					'esignature_base_url' => $this->config->getAppValue('richdocuments', 'esignature_base_url'),
					'esignature_client_id' => $this->config->getAppValue('richdocuments', 'esignature_client_id'),
					'esignature_secret' => $this->config->getAppValue('richdocuments', 'esignature_secret'),
					'hasSettingIframeSupport' => $this->capabilitiesService->hasSettingIframeSupport(),
					'setting_iframe_url' => $this->tokenManager->getUrlSrcForMimeType('Settings'),
				],
			],
			TemplateResponse::RENDER_AS_BLANK
		);
	}

	/**
	 * Tags that no longer exist are dropped from the secure view settings, as
	 * the tag picker cannot resolve them and fails to render.
	 *
	 * @param array<string, ISystemTag> $systemTags
	 */
	private function getAppSettingsWithExistingTags(array $systemTags): array {
		$settings = $this->appConfig->getAppSettings();
		$existingTagIds = array_map('strval', array_keys($systemTags));

		foreach (AppConfig::SECURE_VIEW_TAG_KEYS as $key) {
			if (!isset($settings[$key])) {
				continue;
			}
			$settings[$key] = array_values(array_intersect($settings[$key], $existingTagIds));
		}

		return $settings;
	}

	/**
	 * Tag ids are kept as strings, as they exceed the safe integer range of
	 * JavaScript numbers.
	 *
	 * @param array<string, ISystemTag> $systemTags
	 * @return list<array{id: string, displayName: string, userVisible: bool, userAssignable: bool, canAssign: bool}>
	 */
	private function serializeSystemTags(array $systemTags): array {
		return array_values(array_map(static fn (ISystemTag $tag): array => [
			'id' => $tag->getId(),
			'displayName' => $tag->getName(),
			'userVisible' => $tag->isUserVisible(),
			'userAssignable' => $tag->isUserAssignable(),
			'canAssign' => true,
		], $systemTags));
	}

	#[\Override]
	public function getSection(): string {
		return 'richdocuments';
	}

	#[\Override]
	public function getPriority(): int {
		return 0;
	}
}

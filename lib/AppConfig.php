<?php

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments;

use OCA\Richdocuments\AppInfo\Application;
use OCA\Richdocuments\Service\FederationService;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\GlobalScale\IConfig as GlobalScaleConfig;
use OCP\IConfig;

class AppConfig {
	// URL that Nextcloud will use to connect to Collabora
	public const WOPI_URL = 'wopi_url';
	// URL that the browser will use to connect to Collabora (inherited from the discovery endpoint of Collabora,
	// either wopi_url or what is configured as server_name)
	public const PUBLIC_WOPI_URL = 'public_wopi_url';
	// URL that should be used by Collabora to connect back to Nextcloud (defaults to the users browser host)
	public const WOPI_CALLBACK_URL = 'wopi_callback_url';

	public const FEDERATION_USE_TRUSTED_DOMAINS = 'federation_use_trusted_domains';

	// Further origins of Collabora Online servers that the editor page may register remote links
	// with, separated by commas or spaces. Needed when wopi_url is a cluster proxy that loads the
	// editor from a regional server, so the editor names an endpoint on that server.
	// Default: empty, only the origin of the editor URL from discovery is used.
	public const REMOTE_LINKS_ORIGINS = 'remote_links_origins';

	public const SYSTEM_GS_TRUSTED_HOSTS = 'gs.trustedHosts';

	public const READ_ONLY_FEATURE_LOCK = 'read_only_feature_lock';

	// Load additional mime types (like images) on public share links when hide download is enabled
	// Default: 'no', set to 'yes' to enable
	public const USE_SECURE_VIEW_ADDITIONAL_MIMES = 'use_secure_view_additional_mimes';

	public const PREVIEW_CONVERSION_TIMEOUT = 'preview_conversion_timeout';
	public const PREVIEW_CONVERSION_MAX_FILESIZE = 'preview_conversion_max_filesize';

	private array $defaults = [
		'wopi_url' => '',
		'timeout' => 15,
		'preview_conversion_timeout' => 5,
		'preview_conversion_max_filesize' => 104857600, // 100 MB
		'watermark_text' => '{userId}',
		'watermark_allGroupsList' => [],
		'watermark_allTagsList' => [],
		'watermark_linkTagsList' => [],
		'token_ttl' => 36000, // 10 hours
		'doc_format' => 'ooxml',
	];

	public const WATERMARK_APP_NAMESPACE = 'files';

	public const APP_SETTING_TYPES = [
		'watermark_allGroupsList' => 'array',
		'watermark_allTagsList' => 'array',
		'watermark_linkTagsList' => 'array'
	];

	/** Config keys holding the system tag ids that enforce secure view */
	public const SECURE_VIEW_TAG_KEYS = [
		'watermark_allTagsList',
		'watermark_linkTagsList',
	];

	public function __construct(
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
		private readonly IAppManager $appManager,
		private readonly GlobalScaleConfig $globalScaleConfig,
	) {
	}

	public function getAppNamespace($key) {
		if (str_starts_with($key, 'watermark_')) {
			return self::WATERMARK_APP_NAMESPACE;
		}
		return Application::APPNAME;
	}

	/**
	 * Get a value by key
	 * @param string $key
	 * @param string|null $defaultValue The fallback value if no configuration and global fallback was found.
	 * @return string
	 */
	public function getAppValue($key, $defaultValue = null) {
		if (array_key_exists($key, $this->defaults)) {
			$defaultValue = $this->defaults[$key];
		}
		return $this->config->getAppValue($this->getAppNamespace($key), $key, $defaultValue);
	}

	/**
	 * @return list<string>|string
	 */
	public function getAppValueArray($key) {
		$value = $this->config->getAppValue($this->getAppNamespace($key), $key, '');
		if (array_key_exists($key, self::APP_SETTING_TYPES) && self::APP_SETTING_TYPES[$key] === 'array') {
			$value = $value !== '' ? explode(',', $value) : [];
		}
		return $value;
	}

	/**
	 * Set a value by key
	 * @param string $key
	 * @param string $value
	 * @return void
	 */
	public function setAppValue($key, $value) {
		$this->config->setAppValue($this->getAppNamespace($key), $key, $value);
	}

	/**
	 * Get all app settings
	 * @return array
	 */
	public function getAppSettings(): array {
		$result = [];
		$keys = $this->config->getAppKeys(Application::APPNAME);
		foreach ($keys as $key) {
			$value = $this->getAppValueArray($key);
			$value = $value === 'yes' ? true : $value;
			$result[$key] = $value === 'no' ? false : $value;
		}

		$keys = $this->config->getAppKeys(self::WATERMARK_APP_NAMESPACE);
		foreach ($keys as $key) {
			if (str_starts_with($key, 'watermark_')) {
				$value = $this->getAppValueArray($key);
				$value = $value === 'yes' ? true : $value;
				$result[$key] = $value === 'no' ? false : $value;
			}
		}

		return $result;
	}

	/**
	 * Returns a list of trusted domains from the gs.trustedHosts config
	 */
	public function getGlobalScaleTrustedHosts(): array {
		return $this->config->getSystemValue(self::SYSTEM_GS_TRUSTED_HOSTS, []);
	}

	/**
	 * Returns if federation trusted domains should be always allowed for federated editing
	 */
	public function isTrustedDomainAllowedForFederation(): bool {
		return $this->config->getAppValue(Application::APPNAME, self::FEDERATION_USE_TRUSTED_DOMAINS, 'no') === 'yes';
	}

	public function getCollaboraUrlPublic(): string {
		return rtrim($this->config->getAppValue(Application::APPNAME, self::PUBLIC_WOPI_URL, $this->getCollaboraUrlInternal()), '/');
	}

	public function getCollaboraUrlInternal(): string {
		return rtrim($this->config->getAppValue(Application::APPNAME, self::WOPI_URL, ''), '/');
	}

	public function getNextcloudUrl(): string {
		return rtrim($this->config->getAppValue(Application::APPNAME, self::WOPI_CALLBACK_URL, ''), '/');
	}

	public function getDisableCertificateValidation(): bool {
		return $this->config->getAppValue(Application::APPNAME, 'disable_certificate_verification', 'no') === 'yes';
	}

	public function getUseGroups(): ?array {
		$groups = $this->config->getAppValue(Application::APPNAME, 'use_groups', '');
		if ($groups === '') {
			return null;
		}

		return $this->splitGroups($groups);
	}

	public function getEditGroups(): ?array {
		$groups = $this->config->getAppValue(Application::APPNAME, 'edit_groups', '');
		if ($groups === '') {
			return null;
		}

		return $this->splitGroups($groups);
	}

	public function isReadOnlyFeatureLocked(): bool {
		return $this->config->getAppValue(Application::APPNAME, self::READ_ONLY_FEATURE_LOCK, 'no') === 'yes';
	}

	private function splitGroups(string $groupString): array {
		return explode('|', $groupString);
	}

	/**
	 * Allow to override values from the WOPI checkFileInfo response through app config
	 */
	public function getWopiOverride(): array {
		$wopiOverride = $this->config->getAppValue(Application::APPNAME, 'wopi_override', '');
		if ($wopiOverride !== '') {
			$wopiOverride = json_decode($wopiOverride, true);
			return $wopiOverride ?: [];
		}
		return [];
	}

	public function useSecureViewAdditionalMimes(): bool {
		return $this->config->getAppValue(Application::APPNAME, self::USE_SECURE_VIEW_ADDITIONAL_MIMES, 'no') === 'yes';
	}

	public function getMimeTypes(): array {
		return array_merge(
			Capabilities::MIMETYPES,
			Capabilities::MIMETYPES_MSOFFICE,
			Capabilities::MIMETYPES_OPTIONAL,
		);
	}

	public function getDomainList(): array {
		$urls = array_merge(
			[ $this->domainOnly($this->getCollaboraUrlPublic()) ],
			$this->getFederationDomains(),
			$this->getGSDomains()
		);

		return array_map(fn ($url) => idn_to_ascii($url), array_filter($urls));
	}

	private function getFederationDomains(): array {
		if (!$this->appManager->isEnabledForUser('federation')) {
			return [];
		}

		$federationService = \OCP\Server::get(FederationService::class);
		$trustedNextcloudDomains = array_filter(array_map(fn ($server) => $federationService->isTrustedRemote($server) ? $server : null, $federationService->getTrustedServers()));

		$trustedCollaboraDomains = array_filter(array_map(function ($server) use ($federationService) {
			try {
				return $federationService->getRemoteCollaboraURL($server);
			} catch (\Exception) {
				// If there is no remote collabora server we can just skip that
				return null;
			}
		}, $trustedNextcloudDomains));

		return array_map(fn ($url): string => $this->domainOnly($url), array_merge($trustedNextcloudDomains, $trustedCollaboraDomains));
	}

	public function isPreviewGenerationEnabled(): bool {
		return $this->appConfig->getAppValueBool('preview_generation', true, lazy: true);
	}

	/**
	 * Returns the timeout in seconds for preview conversion requests to Collabora.
	 */
	public function getPreviewConversionTimeout(): int {
		return (int)$this->getAppValue(self::PREVIEW_CONVERSION_TIMEOUT);
	}

	/**
	 * Returns the maximum file size in bytes for which preview conversion is attempted.
	 * Files larger than this limit will be skipped and return no preview.
	 */
	public function getPreviewConversionMaxFileSize(): int {
		return (int)$this->getAppValue(self::PREVIEW_CONVERSION_MAX_FILESIZE);
	}

	private function getGSDomains(): array {
		if (!$this->globalScaleConfig->isGlobalScaleEnabled()) {
			return [];
		}

		return $this->getGlobalScaleTrustedHosts();
	}

	/**
	 * The origins configured in remote_links_origins, as scheme://host[:port]. Entries that are
	 * not an http or https URL with a host are left out.
	 *
	 * @return list<string>
	 */
	public function getRemoteLinksOrigins(): array {
		$value = $this->config->getAppValue(Application::APPNAME, self::REMOTE_LINKS_ORIGINS, '');
		$origins = [];
		foreach (preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
			$parsedUrl = parse_url($entry);
			$scheme = strtolower($parsedUrl['scheme'] ?? '');
			if (!in_array($scheme, ['http', 'https'], true) || empty($parsedUrl['host'])) {
				continue;
			}
			$origins[] = $scheme . '://' . strtolower($parsedUrl['host']) . (isset($parsedUrl['port']) ? ':' . $parsedUrl['port'] : '');
		}
		return array_values(array_unique($origins));
	}

	/**
	 * Strips the path and query parameters from the URL.
	 */
	public function domainOnly(string $url): string {
		$parsedUrl = parse_url($url);
		$scheme = isset($parsedUrl['scheme']) ? $parsedUrl['scheme'] . '://' : '';
		$host = $parsedUrl['host'] ?? '';
		$port = isset($parsedUrl['port']) ? ':' . $parsedUrl['port'] : '';
		return "$scheme$host$port";
	}
}

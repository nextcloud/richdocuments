<?php

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Service;

use OCA\Richdocuments\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

class CapabilitiesService extends CachedRequestService {

	public const DEFAULT_PRODUCT_NAME = 'Collabora Online';

	private ?array $capabilities = null;

	public function __construct(
		private readonly IClientService $clientService,
		private readonly ICacheFactory $cacheFactory,
		private readonly IAppDataFactory $appDataFactory,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private readonly IConfig $config,
		private readonly IAppManager $appManager,
	) {
		parent::__construct(
			$this->clientService,
			$this->cacheFactory,
			$this->appDataFactory,
			$this->appConfig,
			$this->logger,
			'capabilities',
		);
	}

	public function getCapabilities() {
		if (!$this->capabilities) {
			$this->capabilities = $this->getParsedCapabilities();
		}

		if (!is_array($this->capabilities)) {
			return [];
		}

		return $this->capabilities;
	}

	public function getProductVersion(): ?string {
		return $this->getCapabilities()['productVersion'] ?? null;
	}

	public function getProductHash(): ?string {
		return $this->getCapabilities()['productVersionHash'] ?? null;
	}

	public function getServerProductName(): ?string {
		return $this->getCapabilities()['productName'] ?? null;
	}

	public function hasTemplateSource(): bool {
		return $this->getCapabilities()['hasTemplateSource'] ?? false;
	}

	public function hasZoteroSupport(): bool {
		return $this->getCapabilities()['hasZoteroSupport'] ?? false;
	}

	public function hasSettingIframeSupport(): bool {
		return $this->getCapabilities()['hasSettingIframeSupport'] ?? false;
	}

	/**
	 * Whether the server imports slides from other presentations through remote links.
	 */
	public function hasSlideImportSupport(): bool {
		return ($this->getCapabilities()['hasSlideImportSupport'] ?? false)
			&& $this->isVersionAtLeast('26.04.6.3');
	}

	public function hasWASMSupport(): bool {
		return $this->getCapabilities()['hasWASMSupport'] ?? false;
	}

	public function hasDocumentSigningSupport(): bool {
		return $this->getCapabilities()['hasDocumentSigningSupport'] ?? false;
	}

	public function hasFormFilling(): bool {
		$productVersion = $this->getCapabilities()['productVersion'] ?? '0.0.0.0';
		return $this->isVersionAtLeast('24.04.5.2') || $productVersion === '0.0.0.0';
	}

	private function isVersionAtLeast(string $version): bool {
		$productVersion = $this->getCapabilities()['productVersion'] ?? '0.0.0.0';
		return version_compare($productVersion, $version, '>=');
	}

	public function getProductName(): string {
		$theme = $this->config->getAppValue(Application::APPNAME, 'theme', 'nextcloud');
		$name = $this->getCapabilities()['productName'] ?? null;

		if ($theme !== 'nextcloud' && is_string($name) && trim($name) !== '') {
			return $name;
		}

		return self::DEFAULT_PRODUCT_NAME;
	}

	public function isEnterprise(): bool {
		return ($this->getCapabilities()['productName'] ?? false) === 'Collabora Online';
	}

	public function isCode(): bool {
		return ($this->getCapabilities()['productName'] ?? false) === 'Collabora Online Development Edition';
	}

	public function hasWopiAccessCheck(): bool {
		return $this->getCapabilities()['hasWopiAccessCheck'] ?? false;
	}

	public function hasOtherOOXMLApps(): bool {
		if ($this->appManager->isEnabledForUser('officeonline')) {
			return true;
		}

		if ($this->appManager->isEnabledForUser('onlyoffice')) {
			return true;
		}

		return false;
	}

	public function getCapabilitiesEndpoint(): ?string {
		$remoteHost = $this->config->getAppValue('richdocuments', 'wopi_url');
		if ($remoteHost === '') {
			return null;
		}
		return rtrim($remoteHost, '/') . '/hosting/capabilities';
	}

	#[\Override]
	public function fetch(): string {
		$this->capabilities = null;
		return parent::fetch();
	}

	#[\Override]
	protected function sendRequest(IClient $client): string {
		$response = $client->get($this->getCapabilitiesEndpoint(), $this->getDefaultRequestOptions());
		return (string)$response->getBody();
	}

	private function getParsedCapabilities() {
		$response = $this->get();
		if (!$response) {
			return [];
		}
		return json_decode($response, true);
	}
}

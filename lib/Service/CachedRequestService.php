<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Service;

use OCA\Richdocuments\AppInfo\Application;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\GenericFileException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

abstract class CachedRequestService {
	public function __construct(
		private readonly IClientService $clientService,
		private readonly ICacheFactory $cacheFactory,
		private readonly IAppDataFactory $appDataFactory,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private readonly string $cacheKey,
	) {
	}

	/**
	 * Method to implement sending a request and returning the result as a string
	 * @throw \Exception in case the request fails
	 */
	abstract protected function sendRequest(IClient $client): string;

	public function get(): ?string {
		$cache = $this->cacheFactory->createDistributed('richdocuments');

		if ($cached = $cache->get($this->cacheKey)) {
			return $cached;
		}

		try {
			$folder = $this->getAppDataFolder();
			if ($folder->fileExists($this->cacheKey)) {
				$value = $folder->getFile($this->cacheKey)->getContent();
				try {
					$cache->set($this->cacheKey, $value, 3600);
				} catch (\Throwable $e) {
					$this->logger->warning('Could not write remote data to cache for ' . $this->cacheKey, ['exception' => $e]);
				}
				return $value;
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not read cached remote data for ' . $this->cacheKey, ['exception' => $e]);
		}

		return null;
	}

	public function getLastUpdate(): ?int {
		$folder = $this->getAppDataFolder();
		if (!$folder->fileExists($this->cacheKey)) {
			return null;
		}
		return $folder->getFile($this->cacheKey)->getMTime();
	}

	/**
	 * Cached value will be kept if the request fails
	 *
	 * @throws \Exception
	 */
	public function fetch(): string {
		$cache = $this->cacheFactory->createDistributed('richdocuments');
		$client = $this->clientService->newClient();

		$startTime = microtime(true);
		$response = $this->sendRequest($client);
		$duration = round(((microtime(true) - $startTime)), 3);
		$this->logger->info("Fetched remote endpoint from $this->cacheKey in $duration seconds");

		if ($this->cacheMatches($cache, $response) && $this->storedFileExists()) {
			$this->logger->debug("Remote data for {$this->cacheKey} matches cache, skipping appdata write.");
		} else {
			$this->writeIfChanged($response);
		}

		$cache->set($this->cacheKey, $response);
		return $response;
	}

	public function resetCache(): void {
		$cache = $this->cacheFactory->createDistributed('richdocuments');
		$cache->remove($this->cacheKey);

		try {
			$folder = $this->getAppDataFolder();
			if ($folder->fileExists($this->cacheKey)) {
				$folder->getFile($this->cacheKey)->delete();
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not remove cached remote data for ' . $this->cacheKey, ['exception' => $e]);
		}
	}

	protected function getDefaultRequestOptions(): array {
		$options = RemoteOptionsService::getDefaultOptions();

		if ($this->appConfig->getValueString('richdocuments', 'disable_certificate_verification') === 'yes') {
			$options['verify'] = false;
		}

		if ($this->isProxyStarting()) {
			$options['timeout'] = 180;
		}

		return $options;
	}

	private function getAppDataFolder(): ISimpleFolder {
		$appData = $this->appDataFactory->get(Application::APPNAME);
		try {
			$folder = $appData->getFolder('remoteData');
		} catch (NotFoundException) {
			$folder = $appData->newFolder('remoteData');
		}
		return $folder;
	}

	/**
	 * Checks if the Collabora proxy (i.e. built-in CODE app) is in-use and, if so, whether it is currently
	 * initializing ("starting" or "restarting").
	 *
	 * @return bool True if proxy is initializing; false otherwise.
	 */
	private function isProxyStarting(): bool {
		$url = $this->appConfig->getValueString('richdocuments', 'wopi_url', '');
		$proxyPos = strrpos($url, 'proxy.php');

		if ($proxyPos === false) {
			return false;
		}

		// Build endpoint for status checking
		$statusUrl = substr($url, 0, $proxyPos) . 'proxy.php?status';

		$options = [
			'timeout' => 5,
			'nextcloud' => ['allow_local_address' => true]
		];

		if ($this->appConfig->getValueString('richdocuments', 'disable_certificate_verification') === 'yes') {
			$options['verify'] = false;
		}

		try {
			$client = $this->clientService->newClient();
			$response = $client->get($statusUrl, $options);

			$statusCode = $response->getStatusCode();

			if ($statusCode !== 200) {
				$this->logger->debug("isProxyStarting: Proxy status endpoint returned non-200 code: {$statusCode} url={$statusUrl}");
				return false;
			}

			$bodyRaw = $response->getBody();
			$body = json_decode($bodyRaw, true);

			if (!is_array($body) || !isset($body['status'])) {
				$this->logger->debug("isProxyStarting: Unexpected response format from proxy: url={$statusUrl} body={$bodyRaw}");
				return false;
			}

			if ($body['status'] === 'error') {
				$errorDetail = $body['error'] ?? '';
				$this->logger->error("isProxyStarting: Proxy returned status 'error'. url={$statusUrl} error=\"{$errorDetail}\"");
				return false;
			}

			if ($body['status'] === 'OK') {
				$this->logger->debug("isProxyStarting: Proxy status is OK at url={$statusUrl} (already started)");
				return false;
			}

			if ($body['status'] === 'starting' || $body['status'] === 'restarting') {
				$this->logger->debug("isProxyStarting: Proxy is '{$body['status']}' at url={$statusUrl}");
				return true;
			}

			// Defensive fallback
			$this->logger->debug("isProxyStarting: Proxy status is '{$body['status']}' at url={$statusUrl} (not starting)");
			return false;
		} catch (\Throwable $e) {
			$this->logger->debug(
				"isProxyStarting: Exception contacting proxy status endpoint at {$statusUrl}: {$e->getMessage()}",
				['exception' => $e]
			);
			return false;
		}
	}

	/**
	 * Checks if the stored file exists in appdata.
	 *
	 * @return bool True if the file exists; false otherwise.
	 */
	private function storedFileExists(): bool {
		try {
			$this->getAppDataFolder()->getFile($this->cacheKey);
			return true;
		} catch (NotFoundException) {
			return false;
		}
	}

	/**
	 * Checks if the distributed cache already holds the same response.
	 * A cache read error is treated as a cache miss, so the file is still written.
	 *
	 * @return bool True if the cached value matches the response; false otherwise.
	 */
	private function cacheMatches(ICache $cache, string $response): bool {
		try {
			return $cache->get($this->cacheKey) === $response;
		} catch (\Throwable $e) {
			$this->logger->warning("Could not read remote data for {$this->cacheKey} from cache.", ['exception' => $e]);
			return false;
		}
	}

	/**
	 * Only write the remote data to appdata if it differs from the stored copy, to avoid unnecessary disk writes.
	 */
	private function writeIfChanged(string $content): void {
		$folder = $this->getAppDataFolder();

		try {
			$file = $folder->getFile($this->cacheKey);
		} catch (NotFoundException) {
			$folder->newFile($this->cacheKey, $content);
			return;
		}

		try {
			if ($file->getContent() === $content) {
				$this->logger->debug("Remote data for {$this->cacheKey} is unchanged, skipping write.");
				return;
			}
		} catch (NotFoundException|GenericFileException|NotPermittedException|LockedException $e) {
			$this->logger->warning("Could not read existing remote data for {$this->cacheKey} to compare before writing.", ['exception' => $e]);
		}

		$folder->newFile($this->cacheKey, $content);
	}
}

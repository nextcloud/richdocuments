<?php

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Richdocuments\Preview;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Capabilities;
use OCA\Richdocuments\Service\RemoteService;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\ICacheFactory;
use OCP\IImage;
use OCP\Image;
use OCP\IMemcache;
use OCP\Preview\IProviderV2;
use Psr\Log\LoggerInterface;

abstract class Office implements IProviderV2 {
	/**
	 * Lower bound for a conversion marker's lifetime. Must cover a conversion
	 * Collabora keeps running after our request gave up — its own duration cap
	 * is limit_convert_secs (about 100 s on a default Collabora setup).
	 */
	private const MARKER_TTL_MIN = 120;

	private readonly array $capabilities;

	public function __construct(
		private readonly RemoteService $remoteService,
		private readonly LoggerInterface $logger,
		private readonly AppConfig $appConfig,
		private readonly ICacheFactory $cacheFactory,
		Capabilities $capabilities,
	) {
		$this->capabilities = $capabilities->getCapabilities()['richdocuments'] ?? [];
	}

	#[\Override]
	public function isAvailable(FileInfo $file): bool {
		if (isset($this->capabilities['collabora']['convert-to']['available'])) {
			return (bool)$this->capabilities['collabora']['convert-to']['available'] && $this->appConfig->isPreviewGenerationEnabled();
		}
		return false;
	}

	#[\Override]
	public function getThumbnail(File $file, int $maxX, int $maxY): ?IImage {
		$fileSize = $file->getSize();
		if ($fileSize === 0) {
			return null;
		}

		$maxFileSize = $this->appConfig->getPreviewConversionMaxFileSize();
		if ($fileSize > $maxFileSize) {
			$this->logger->debug('Skipping preview conversion: file size {size} exceeds limit {limit}', [
				'size' => $fileSize,
				'limit' => $maxFileSize,
			]);
			return null;
		}

		// A conversion we gave up on keeps running on the Collabora side, so
		// retrying right away only piles up work there. Claim this file
		// version atomically and suppress further attempts until it expires.
		$cache = $this->cacheFactory->createDistributed('richdocuments_preview');
		$markerKey = 'conversion-' . $file->getId() . '-' . $file->getEtag();
		$markerTtl = max(2 * $this->appConfig->getPreviewConversionTimeout(), self::MARKER_TTL_MIN);
		if ($cache instanceof IMemcache && !$cache->add($markerKey, 'in-flight', $markerTtl)) {
			$this->logger->debug('Skipping preview conversion: already attempted on this file version');
			return null;
		}

		try {
			$response = $this->remoteService->convertFileTo($file, 'png', $this->appConfig->getPreviewConversionTimeout());
			$image = new Image();
			$image->loadFromData($response);

			if ($image->valid()) {
				$cache->remove($markerKey);
				$image->scaleDownToFit($maxX, $maxY);
				return $image;
			}
			$this->logger->info('Failed to convert preview: invalid image data returned');
		} catch (\Exception $e) {
			$this->logger->info('Failed to convert preview: ' . $e->getMessage(), ['exception' => $e]);
		}

		$cache->set($markerKey, 'failed', $markerTtl);
		return null;
	}
}

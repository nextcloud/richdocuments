<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Preview;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Capabilities;
use OCA\Richdocuments\Preview\Office;
use OCA\Richdocuments\Service\RemoteService;
use OCP\Files\File;
use OCP\ICacheFactory;
use OCP\IMemcache;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class OfficeTest extends TestCase {
	private RemoteService&MockObject $remoteService;
	private LoggerInterface&MockObject $logger;
	private AppConfig&MockObject $appConfig;
	private Capabilities&MockObject $capabilities;
	private ICacheFactory&MockObject $cacheFactory;
	private IMemcache $markerCache;
	private Office $provider;

	protected function setUp(): void {
		parent::setUp();

		$this->remoteService = $this->createMock(RemoteService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->appConfig = $this->createMock(AppConfig::class);
		$this->capabilities = $this->createMock(Capabilities::class);
		$this->capabilities->method('getCapabilities')->willReturn(['richdocuments' => []]);
		$this->markerCache = new class implements IMemcache {
			private array $data = [];

			public function get($key) {
				return $this->data[$key] ?? null;
			}

			public function set($key, $value, $ttl = 0) {
				$this->data[$key] = $value;
				return true;
			}

			public function hasKey($key) {
				return isset($this->data[$key]);
			}

			public function remove($key) {
				unset($this->data[$key]);
				return true;
			}

			public function clear($prefix = '') {
				$this->data = [];
				return true;
			}

			public function add($key, $value, $ttl = 0) {
				if (isset($this->data[$key])) {
					return false;
				}
				$this->data[$key] = $value;
				return true;
			}

			public function inc($key, $step = 1) {
				return $this->data[$key] = ($this->data[$key] ?? 0) + $step;
			}

			public function dec($key, $step = 1) {
				return $this->data[$key] = ($this->data[$key] ?? 0) - $step;
			}

			public function cas($key, $old, $new) {
				if (($this->data[$key] ?? null) === $old) {
					$this->data[$key] = $new;
					return true;
				}
				return false;
			}

			public function cad($key, $old) {
				if (($this->data[$key] ?? null) === $old) {
					unset($this->data[$key]);
					return true;
				}
				return false;
			}

			public function ncad(string $key, mixed $old): bool {
				return $this->cad($key, $old);
			}

			public static function isAvailable(): bool {
				return true;
			}
		};
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cacheFactory->method('createDistributed')->willReturn($this->markerCache);

		$this->provider = new class($this->remoteService, $this->logger, $this->appConfig, $this->cacheFactory, $this->capabilities) extends Office {
			#[\Override]
			public function getMimeType(): string {
				return '/application\\/test/';
			}
		};
	}

	public function testGetThumbnailSkipsConversionWhenFileIsTooLarge(): void {
		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('getSize')->willReturn(101 * 1024 * 1024);

		$this->appConfig->expects($this->once())
			->method('getPreviewConversionMaxFileSize')
			->willReturn(100 * 1024 * 1024);
		$this->remoteService->expects($this->never())->method('convertFileTo');

		$result = $this->provider->getThumbnail($file, 64, 64);

		$this->assertNull($result);
	}

	public function testGetThumbnailReturnsNullForEmptyFile(): void {
		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('getSize')->willReturn(0);

		$this->appConfig->expects($this->never())->method('getPreviewConversionMaxFileSize');
		$this->remoteService->expects($this->never())->method('convertFileTo');

		$result = $this->provider->getThumbnail($file, 64, 64);

		$this->assertNull($result);
	}

	public function testGetThumbnailAttemptsConversionWhenFileSizeIsExactlyAtLimit(): void {
		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('getSize')->willReturn(100 * 1024 * 1024);

		$this->appConfig->expects($this->once())
			->method('getPreviewConversionMaxFileSize')
			->willReturn(100 * 1024 * 1024);
		// Conversion is attempted; throw to keep the test simple (image loading is not unit-tested here)
		$this->remoteService->expects($this->once())
			->method('convertFileTo')
			->with($file, 'png')
			->willThrowException(new \Exception('conversion failed'));

		$result = $this->provider->getThumbnail($file, 64, 64);

		$this->assertNull($result);
	}

	public function testGetThumbnailReturnsNullWhenConversionFails(): void {
		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('getSize')->willReturn(1024);

		$this->appConfig->expects($this->once())
			->method('getPreviewConversionMaxFileSize')
			->willReturn(100 * 1024 * 1024);
		$this->remoteService->expects($this->once())
			->method('convertFileTo')
			->with($file, 'png')
			->willThrowException(new \Exception('conversion failed'));

		$result = $this->provider->getThumbnail($file, 64, 64);

		$this->assertNull($result);
	}

	public function testGetThumbnailSkipsConversionWhileMarkerIsSet(): void {
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(1024);
		$file->method('getId')->willReturn(42);
		$file->method('getEtag')->willReturn('etag1');
		$this->markerCache->set('conversion-42-etag1', 'in-flight', 120);

		$this->appConfig->method('getPreviewConversionMaxFileSize')->willReturn(100 * 1024 * 1024);
		$this->remoteService->expects($this->never())->method('convertFileTo');

		$this->assertNull($this->provider->getThumbnail($file, 64, 64));
	}

	public function testGetThumbnailMarksFailureAndSuppressesRetryOnSameVersion(): void {
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(1024);
		$file->method('getId')->willReturn(42);
		$file->method('getEtag')->willReturn('etag1');

		$this->appConfig->method('getPreviewConversionMaxFileSize')->willReturn(100 * 1024 * 1024);
		$this->remoteService->expects($this->once())
			->method('convertFileTo')
			->willThrowException(new \Exception('conversion timed out'));

		$this->assertNull($this->provider->getThumbnail($file, 64, 64));
		$this->assertSame('failed', $this->markerCache->get('conversion-42-etag1'));
		// The retry is suppressed while the failed marker is set
		$this->assertNull($this->provider->getThumbnail($file, 64, 64));
	}

	public function testGetThumbnailRetriesAfterFileVersionChanges(): void {
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(1024);
		$file->method('getId')->willReturn(42);
		$file->method('getEtag')->willReturnOnConsecutiveCalls('etag1', 'etag2');

		$this->appConfig->method('getPreviewConversionMaxFileSize')->willReturn(100 * 1024 * 1024);
		$this->remoteService->expects($this->exactly(2))
			->method('convertFileTo')
			->willThrowException(new \Exception('conversion timed out'));

		$this->assertNull($this->provider->getThumbnail($file, 64, 64));
		$this->assertNull($this->provider->getThumbnail($file, 64, 64));
	}

	public function testGetThumbnailRemovesMarkerOnSuccess(): void {
		if (!class_exists(\OC\Image::class)) {
			$this->markTestSkipped('needs the server bootstrap (OCP\\Image extends OC\\Image)');
		}
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(1024);
		$file->method('getId')->willReturn(42);
		$file->method('getEtag')->willReturn('etag1');
		$this->markerCache->set('conversion-42-etag1', 'in-flight', 120);
		$this->markerCache->remove('conversion-42-etag1');

		$this->appConfig->method('getPreviewConversionMaxFileSize')->willReturn(100 * 1024 * 1024);
		$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
		$this->remoteService->expects($this->once())
			->method('convertFileTo')
			->willReturn($png);

		$result = $this->provider->getThumbnail($file, 64, 64);

		$this->assertNotNull($result);
		$this->assertNull($this->markerCache->get('conversion-42-etag1'));
	}
}

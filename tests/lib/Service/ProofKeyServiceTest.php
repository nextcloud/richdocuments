<?php

declare(strict_types = 1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments;

use DateTimeImmutable;
use OCA\Richdocuments\Service\DiscoveryService;
use OCA\Richdocuments\Service\ProofKeyService;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ProofKeyServiceTest extends TestCase {
	private ProofKeyService $proofKeyService;

	public function setUp(): void {
		parent::setUp();

		$clientService = $this->createStub(IClientService::class);
		$cacheFactory = $this->createStub(ICacheFactory::class);
		$appDataFactory = $this->createStub(IAppDataFactory::class);
		$appConfig = $this->createStub(IAppConfig::class);
		$logger = $this->createStub(LoggerInterface::class);
		$config = $this->createStub(IConfig::class);

		$discoveryService = $this->getMockBuilder(DiscoveryService::class)
			->setConstructorArgs([
				$clientService,
				$cacheFactory,
				$appDataFactory,
				$appConfig,
				$logger,
				$config
			])
			->onlyMethods(['get'])
			->getMock();

		$this->proofKeyService = new ProofKeyService($discoveryService);
	}

	public function testTicksToUnixTimestamp(): void {
		// .NET ticks representing the Unix epoch
		$ticksUnixEpoch = 621355968000000000;

		// The conversion should result in a Unix timestamp of 0
		$expectedUnixTimestamp = 0;

		$unixTimestamp = $this->proofKeyService->ticksToUnixTimestamp($ticksUnixEpoch);

		$this->assertEquals($expectedUnixTimestamp, $unixTimestamp);
	}

	public function testIsOldTimestamp(): void {
		$now = new DateTimeImmutable();

		$validAge = $now->modify('-10 minutes');
		$isOld = $this->proofKeyService->isOldTimestamp($validAge->getTimestamp());
		$this->assertFalse($isOld);

		$invalidAge = $now->modify('-30 minutes');
		$isOld = $this->proofKeyService->isOldTimestamp($invalidAge->getTimestamp());
		$this->assertTrue($isOld);
	}
}

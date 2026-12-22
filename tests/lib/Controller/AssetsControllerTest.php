<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Controller;

use OCA\Richdocuments\Controller\AssetsController;
use OCA\Richdocuments\Db\Asset;
use OCA\Richdocuments\Db\AssetMapper;
use OCA\Richdocuments\Helper;
use OCA\Richdocuments\Service\UserScopeService;
use OCP\AppFramework\Http;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToImage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AssetsControllerTest extends TestCase {
	private AssetMapper&MockObject $assetMapper;
	private IRootFolder&MockObject $rootFolder;
	private IManager&MockObject $taskProcessingManager;
	private AssetsController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->assetMapper = $this->createMock(AssetMapper::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->taskProcessingManager = $this->createMock(IManager::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->controller = new AssetsController(
			'richdocuments',
			$this->createMock(IRequest::class),
			$this->assetMapper,
			$this->rootFolder,
			'alice',
			$this->createMock(UserScopeService::class),
			$this->createMock(IURLGenerator::class),
			$this->taskProcessingManager,
			$l10n,
			$this->createMock(Helper::class),
		);
	}

	private function givenTask(string $userId, array $images): void {
		$task = new Task(TextToImage::ID, [], 'assistant', $userId);
		$task->setOutput(['images' => $images]);
		$this->taskProcessingManager->method('getTask')->with(7)->willReturn($task);
	}

	private function givenFile(int $fileId): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($fileId);
		$file->method('getName')->willReturn('image');
		$file->method('getExtension')->willReturn('.png');
		$this->rootFolder->method('getFirstNodeById')->with($fileId)->willReturn($file);
	}

	#[Test]
	public function createFromTaskIgnoresFileIdsNotInTaskOutput(): void {
		$this->givenTask('alice', [42]);
		$this->assetMapper->expects($this->never())->method('newAsset');

		$response = $this->controller->createFromTask(7, [99]);

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	#[Test]
	public function createFromTaskDoesNotResolveFilesOutsideTaskOutput(): void {
		$this->givenTask('alice', [42]);
		$this->givenFile(1);
		$this->assetMapper->expects($this->never())->method('newAsset');

		$response = $this->controller->createFromTask(7, [true]);

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	#[Test]
	public function createFromTaskMatchesNumericStringOutputIds(): void {
		$this->givenTask('alice', ['42']);
		$this->givenFile(42);
		$asset = new Asset();
		$asset->setToken('asset-token');
		$this->assetMapper->expects($this->once())
			->method('newAsset')
			->with('alice', 42)
			->willReturn($asset);

		$response = $this->controller->createFromTask(7, [42]);

		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
	}

	#[Test]
	public function createFromTaskCastsFileIdBeforeLookup(): void {
		$this->givenTask('alice', [42]);
		$this->givenFile(42);
		$asset = new Asset();
		$asset->setToken('asset-token');
		$this->assetMapper->expects($this->once())
			->method('newAsset')
			->with('alice', 42)
			->willReturn($asset);

		$response = $this->controller->createFromTask(7, ['42abc']);

		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
	}

	#[Test]
	public function createFromTaskRejectsTaskOfAnotherUser(): void {
		$this->givenTask('bob', [42]);
		$this->assetMapper->expects($this->never())->method('newAsset');

		$response = $this->controller->createFromTask(7, [42]);

		$this->assertEquals(Http::STATUS_FORBIDDEN, $response->getStatus());
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Richdocuments\Controller;

use OCA\Richdocuments\Controller\TemplatesController;
use OCA\Richdocuments\Service\AuditService;
use OCA\Richdocuments\TemplateManager;
use OCP\AppFramework\Http;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\IPreview;
use OCP\IRequest;
use OCP\Util;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TemplatesControllerTest extends TestCase {
	private IRequest $request;
	private IL10N $l10n;
	private TemplateManager $manager;
	private IMimeTypeDetector $mimeTypeDetector;
	private LoggerInterface $logger;
	private AuditService $auditService;

	protected function setUp(): void {
		parent::setUp();

		$this->auditService = $this->createMock(AuditService::class);

		$this->request = $this->createMock(IRequest::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->manager = $this->createMock(TemplateManager::class);
		$this->mimeTypeDetector = $this->createMock(IMimeTypeDetector::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->l10n->method('t')->willReturnArgument(0);
	}

	private function makeController(): TemplatesController {
		return new TemplatesController(
			'richdocuments',
			$this->request,
			$this->l10n,
			$this->manager,
			$this->createMock(IPreview::class),
			$this->mimeTypeDetector,
			$this->logger,
			$this->auditService,
		);
	}

	private function givenUploadedFile(?array $file): void {
		$this->request->method('getUploadedFile')->with('files')->willReturn($file);
	}

	private function getMessage(Http\Response $response): ?string {
		return $response->getData()['data']['message'] ?? null;
	}

	public static function uploadErrorProvider(): array {
		$tooBig = 'File is too big. The maximum upload size is %s';

		return [
			'exceeds upload_max_filesize' => [UPLOAD_ERR_INI_SIZE, $tooBig],
			'exceeds MAX_FILE_SIZE' => [UPLOAD_ERR_FORM_SIZE, $tooBig],
			'no file submitted' => [UPLOAD_ERR_NO_FILE, 'No file was uploaded'],
			'partial upload' => [UPLOAD_ERR_PARTIAL, 'Failed to upload the file'],
			'missing temp dir' => [UPLOAD_ERR_NO_TMP_DIR, 'Failed to upload the file'],
			'write failed' => [UPLOAD_ERR_CANT_WRITE, 'Failed to upload the file'],
			'stopped by extension' => [UPLOAD_ERR_EXTENSION, 'Failed to upload the file'],
		];
	}

	/**
	 * @dataProvider uploadErrorProvider
	 */
	public function testAddReportsUploadErrors(int $error, string $expectedMessage): void {
		$this->givenUploadedFile([
			'name' => 'template.otp',
			'type' => '',
			'tmp_name' => '',
			'error' => $error,
			'size' => 0,
		]);
		$this->logger->expects($this->once())->method('error');

		$response = $this->makeController()->add();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame($expectedMessage, $this->getMessage($response));
	}

	/**
	 * A failed upload leaves tmp_name empty, and detecting the mime type of an empty path
	 * raises a ValueError that surfaces as a 500 instead of the upload error.
	 *
	 * @dataProvider uploadErrorProvider
	 */
	public function testAddDoesNotDetectMimeTypeOfAFailedUpload(int $error): void {
		$this->givenUploadedFile([
			'name' => 'template.otp',
			'type' => '',
			'tmp_name' => '',
			'error' => $error,
			'size' => 0,
		]);
		$this->mimeTypeDetector->expects($this->never())->method('detect');

		$this->makeController()->add();
	}

	public function testAddRejectsAMissingUpload(): void {
		$this->givenUploadedFile(null);
		$this->mimeTypeDetector->expects($this->never())->method('detect');
		$this->manager->expects($this->never())->method('add');

		$response = $this->makeController()->add();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('Invalid file provided', $this->getMessage($response));
	}

	/**
	 * PHP drops the whole request body when it exceeds post_max_size, so no
	 * uploaded file is available and only the Content-Length shows the cause.
	 */
	public function testAddReportsARequestOverThePostLimitAsTooBig(): void {
		$limit = Util::uploadLimit();
		if (is_float($limit) && is_infinite($limit)) {
			$this->markTestSkipped('PHP has no upload limit configured');
		}

		$this->givenUploadedFile(null);
		$this->request->method('getHeader')
			->with('Content-Length')
			->willReturn((string)($limit + 1));
		$this->manager->expects($this->never())->method('add');

		$response = $this->makeController()->add();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(
			'File is too big. The maximum upload size is %s',
			$this->getMessage($response)
		);
	}

	public function testAddRejectsAFileThatWasNotUploaded(): void {
		$this->givenUploadedFile([
			'name' => 'template.otp',
			'type' => 'application/vnd.oasis.opendocument.presentation-template',
			'tmp_name' => '/etc/passwd',
			'error' => UPLOAD_ERR_OK,
			'size' => 1024,
		]);
		$this->manager->expects($this->never())->method('add');

		$response = $this->makeController()->add();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('Invalid file provided', $this->getMessage($response));
	}

	public function testDeleteAuditsTheTemplate(): void {
		$this->manager->expects($this->once())->method('delete')->with(42)->willReturn(true);
		$this->auditService->expects($this->once())
			->method('log')
			->with(
				'richdocuments.global_template.deleted',
				'Global Collabora template with file id "%s" was deleted',
				['fileId' => 42],
			);

		$response = $this->makeController()->delete(42);

		$this->assertSame(Http::STATUS_NO_CONTENT, $response->getStatus());
	}

	public function testDeleteDoesNotAuditAMissingTemplate(): void {
		$this->manager->method('delete')->willThrowException(new NotFoundException());
		$this->auditService->expects($this->never())->method('log');

		$response = $this->makeController()->delete(42);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	/**
	 * An upload that never reaches {@see TemplateManager::add()} must not be audited. The success
	 * path is guarded by is_uploaded_file(), which no unit test can satisfy, so it is covered by
	 * the integration suite instead.
	 */
	public function testAddDoesNotAuditARejectedUpload(): void {
		$this->givenUploadedFile(null);
		$this->auditService->expects($this->never())->method('log');

		$response = $this->makeController()->add();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}
}

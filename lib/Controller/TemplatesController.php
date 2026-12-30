<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Controller;

use OC\Files\Filesystem;
use OCA\Richdocuments\Service\AuditService;
use OCA\Richdocuments\TemplateManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\Files\File;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\IL10N;
use OCP\IPreview;
use OCP\IRequest;
use OCP\Util;
use Psr\Log\LoggerInterface;

class TemplatesController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IL10N $l10n,
		private readonly TemplateManager $manager,
		private readonly IPreview $preview,
		private readonly IMimeTypeDetector $mimeTypeDetector,
		private readonly LoggerInterface $logger,
		private readonly AuditService $auditService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get preview for a specific template
	 *
	 * @throws NotFoundResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function getPreview(int $fileId,
		int $x = 150,
		int $y = 150,
		bool $a = false,
		bool $forceIcon = true,
		string $mode = 'fill'): DataResponse|FileDisplayResponse {
		if ($x === 0 || $y === 0) {
			return new DataResponse([], Http::STATUS_BAD_REQUEST);
		}

		try {
			$template = $this->manager->get($fileId);
		} catch (NotFoundException) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}

		if ($template instanceof ISimpleFile) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}

		return $this->fetchPreview($template, $x, $y, $a, $forceIcon, $mode);
	}

	/**
	 * Add a global template
	 */
	public function add(): JSONResponse {
		$files = $this->request->getUploadedFile('files');

		// PHP drops the whole body when it exceeds post_max_size
		$contentLength = (int)$this->request->getHeader('Content-Length');
		if (is_null($files) && $contentLength > Util::uploadLimit()) {
			return new JSONResponse(
				['data' => ['message' => $this->getFileTooBigMessage()]],
				Http::STATUS_BAD_REQUEST
			);
		}

		if (!is_null($files)) {
			$error = $files['error'] ?? 0;

			if ($error !== 0) {
				$this->logger->error('Failed to get the uploaded file. PHP file upload error code: ' . $error);
				$message = match ($error) {
					UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => $this->getFileTooBigMessage(),
					UPLOAD_ERR_NO_FILE => $this->l10n->t('No file was uploaded'),
					default => $this->l10n->t('Failed to upload the file'),
				};
				return new JSONResponse(
					['data' => ['message' => $message]],
					Http::STATUS_BAD_REQUEST
				);
			}

			$mimeType = !empty($files['type'] ?? '') ? $files['type'] : $this->mimeTypeDetector->detect($files['tmp_name']);

			if (is_uploaded_file($files['tmp_name']) && !Filesystem::isFileBlacklisted($files['tmp_name'])) {
				if (!$this->manager->isValidTemplateMime($mimeType)) {
					return new JSONResponse(
						['data' => ['message' => $this->l10n->t('Only template files can be uploaded')]],
						Http::STATUS_BAD_REQUEST
					);
				}

				$templateName = $files['name'];
				$templateFile = file_get_contents($files['tmp_name']);

				unlink($files['tmp_name']);

				$template = $this->manager->add($templateName, $templateFile);

				$this->auditService->log(
					'richdocuments.global_template.created',
					'Global Collabora template "%s" was added',
					['name' => $templateName],
				);

				return new JSONResponse(
					['data' => $template],
					Http::STATUS_CREATED
				);
			}
		}

		return new JSONResponse(
			['data' => ['message' => $this->l10n->t('Invalid file provided')]],
			Http::STATUS_BAD_REQUEST
		);
	}

	/**
	 * Delete a global template
	 */
	public function delete(int $fileId): JSONResponse {
		try {
			$this->manager->delete($fileId);

			$this->auditService->log(
				'richdocuments.global_template.deleted',
				'Global Collabora template with file id "%s" was deleted',
				['fileId' => $fileId],
			);

			return new JSONResponse(
				['data' => ['status' => 'success']],
				Http::STATUS_NO_CONTENT
			);
		} catch (NotFoundException) {
			return new JSONResponse(
				['data' => ['message' => $this->l10n->t('Template not found')]],
				Http::STATUS_NOT_FOUND
			);
		}
	}

	private function getFileTooBigMessage(): string {
		return $this->l10n->t(
			'File is too big. The maximum upload size is %s',
			[Util::humanFileSize(Util::uploadLimit())]
		);
	}

	private function fetchPreview(
		File $node,
		int $x,
		int $y,
		bool $a = false,
		bool $forceIcon = true,
		string $mode = IPreview::MODE_FILL): DataResponse|FileDisplayResponse {
		if (!$forceIcon && !$this->preview->isAvailable($node)) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}
		if (!$node->isReadable()) {
			return new DataResponse([], Http::STATUS_FORBIDDEN);
		}

		try {
			$f = $this->preview->getPreview($node, $x, $y, !$a, $mode);
			$response = new FileDisplayResponse($f, Http::STATUS_OK, ['Content-Type' => $f->getMimeType()]);
			$response->cacheFor(3600 * 24);

			return $response;
		} catch (NotFoundException) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		} catch (\InvalidArgumentException) {
			return new DataResponse([], Http::STATUS_BAD_REQUEST);
		}
	}
}

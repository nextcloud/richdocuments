<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Controller;

use OCA\Richdocuments\Service\RemoteLinkService;
use OCA\Richdocuments\WOPI\WopiSrc;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Makes the entries that name presentations the user picked to Collabora Online, for the slide
 * import pane of the document open in the editor. The editor page registers them with Collabora
 * Online itself.
 */
class RemoteLinkController extends Controller {
	/** The most files one picker result turns into entries. */
	private const MAX_FILES = 50;

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private IURLGenerator $urlGenerator,
		private RemoteLinkService $remoteLinkService,
		private WopiSrc $wopiSrc,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Answers with one entry per picked file in links, each with a read only access token of
	 * the user. The WOPISrc of the open document gives the base URL the entries use, so that
	 * Collabora Online sees them on the same host as the document. A persistent link is given
	 * when the user locates a source the document already names, and then exactly one file is
	 * expected.
	 *
	 * @param int[] $fileIds
	 */
	#[NoAdminRequired]
	public function create(string $wopiSrc, array $fileIds, ?string $persistentLink = null): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}

		if (!$this->isValidPersistentLink($persistentLink)) {
			return new JSONResponse(['error' => 'invalid persistent link'], Http::STATUS_BAD_REQUEST);
		}

		if (count($fileIds) === 0 || count($fileIds) > self::MAX_FILES || ($persistentLink !== null && count($fileIds) !== 1)) {
			return new JSONResponse(['error' => 'invalid file list'], Http::STATUS_BAD_REQUEST);
		}

		$base = $this->ownBaseUrl($wopiSrc);
		if ($base === null) {
			return new JSONResponse(['error' => 'invalid WOPISrc'], Http::STATUS_BAD_REQUEST);
		}

		$entries = [];
		foreach ($fileIds as $fileId) {
			if (!is_int($fileId) && !(is_string($fileId) && ctype_digit($fileId))) {
				return new JSONResponse(['error' => 'invalid file id'], Http::STATUS_BAD_REQUEST);
			}
			$fileId = (int)$fileId;

			try {
				$file = $this->remoteLinkService->resolveFileForUser($fileId, $this->userId);
			} catch (NotFoundException) {
				return new JSONResponse(['fileId' => $fileId], Http::STATUS_NOT_FOUND);
			} catch (NotPermittedException) {
				return new JSONResponse(['fileId' => $fileId], Http::STATUS_FORBIDDEN);
			}

			if (!$this->remoteLinkService->isPresentation($file)) {
				return new JSONResponse(['fileId' => $fileId, 'error' => 'not a presentation'], Http::STATUS_BAD_REQUEST);
			}

			try {
				$entries[] = $this->remoteLinkService->buildLinkEntry(
					$file,
					$this->userId,
					$persistentLink ?? $this->remoteLinkService->getPersistentLink($file),
					$base,
				);
			} catch (\Exception $e) {
				$this->logger->warning('Failed to create a token for a remote link', ['exception' => $e]);
				return new JSONResponse(['fileId' => $fileId], Http::STATUS_FORBIDDEN);
			}
		}

		return new JSONResponse(['links' => $entries]);
	}

	private function isValidPersistentLink(?string $persistentLink): bool {
		return $persistentLink === null
			|| ($persistentLink !== ''
				&& strlen($persistentLink) <= RemoteLinkService::MAX_LINK_LENGTH
				&& !preg_match('/[\x00-\x1f\x7f]/', $persistentLink));
	}

	/**
	 * The base URL of a WOPI file URL when it is one under which this instance is reached,
	 * otherwise null.
	 */
	private function ownBaseUrl(string $wopiSrc): ?string {
		$base = $this->wopiSrc->baseUrlFromWopiSrc($wopiSrc);
		if ($base === null) {
			return null;
		}

		$ownBases = [$this->wopiSrc->baseUrl(), trim($this->urlGenerator->getAbsoluteURL(''), '/')];
		return in_array($base, $ownBases, true) ? $base : null;
	}
}

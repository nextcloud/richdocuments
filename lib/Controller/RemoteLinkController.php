<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Controller;

use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Db\WopiMapper;
use OCA\Richdocuments\Helper;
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
 * Online itself, or asks for them to be registered from here with the access token of the open
 * document.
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
		private WopiMapper $wopiMapper,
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
	 * With the access token of the user for the open document, the entries are registered with
	 * Collabora Online from here, for every view the user has of the document, and registered is
	 * true in the answer. The token must be one of the current user for the document named by
	 * the WOPISrc. When Collabora Online refuses the entries, the answer is 502 with its status.
	 *
	 * @param array<mixed> $fileIds
	 */
	#[NoAdminRequired]
	public function create(string $wopiSrc, array $fileIds, ?string $persistentLink = null, #[\SensitiveParameter] ?string $accessToken = null): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}

		if ($accessToken !== null && !$this->isOwnToken($accessToken, $wopiSrc)) {
			return new JSONResponse(['error' => 'invalid access token'], Http::STATUS_FORBIDDEN);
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

		if ($accessToken === null) {
			return new JSONResponse(['links' => $entries]);
		}

		try {
			$status = $this->remoteLinkService->registerLinks($wopiSrc, $accessToken, $entries);
		} catch (\Exception $e) {
			$this->logger->warning('Failed to register remote links with Collabora Online', ['exception' => $e]);
			return new JSONResponse(['error' => 'Collabora Online not reachable'], Http::STATUS_BAD_GATEWAY);
		}
		if ($status !== Http::STATUS_OK) {
			return new JSONResponse(['error' => 'not registered', 'status' => $status], Http::STATUS_BAD_GATEWAY);
		}

		return new JSONResponse(['links' => $entries, 'registered' => true]);
	}

	/**
	 * Whether the token is one of the current user for the document named by the WOPISrc, so
	 * that the entries only ever reach views of the user who asked for them. A token with a
	 * share set belongs to a session that opened the document from a share link, where the
	 * files of the user are not offered.
	 */
	private function isOwnToken(#[\SensitiveParameter] string $accessToken, string $wopiSrc): bool {
		try {
			$wopi = $this->wopiMapper->getWopiForToken($accessToken);
			[$fileId] = Helper::parseFileId(basename(explode('?', $wopiSrc, 2)[0]));
		} catch (\Exception $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return false;
		}

		return $wopi->getTokenType() === Wopi::TOKEN_TYPE_USER
			&& (string)$wopi->getEditorUid() === $this->userId
			&& empty($wopi->getShare())
			&& (int)$wopi->getFileid() === (int)$fileId;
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

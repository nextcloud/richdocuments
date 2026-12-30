<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Service;

use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Helper;
use OCA\Richdocuments\PermissionManager;
use OCA\Richdocuments\TokenManager;
use OCA\Richdocuments\WOPI\WopiSrc;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Http\Client\IClientService;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Remote links let a presentation open in Collabora Online read slides from another
 * presentation of this instance. Each link is stored in the presentation as a persistent link,
 * the internal link of the file. This service makes the entries that name a file to Collabora
 * Online, with a read only access token of the user, and turns a persistent link back into such
 * an entry when Collabora Online asks.
 */
class RemoteLinkService {
	/**
	 * The persistent link under which Collabora Online asks for the files that every user gets
	 * offered from the start. It never names a file.
	 */
	public const DEFAULTS = 'DEFAULTS';

	/** The longest persistent link Collabora Online stores, in bytes. */
	public const MAX_LINK_LENGTH = 1024;

	/** The most persistent links Collabora Online asks about in one request. */
	public const MAX_LINKS = 64;

	private const PRESENTATION_MIME_TYPES = [
		'application/vnd.oasis.opendocument.presentation',
		'application/vnd.oasis.opendocument.presentation-template',
		'application/vnd.oasis.opendocument.presentation-flat-xml',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'application/vnd.openxmlformats-officedocument.presentationml.slideshow',
		'application/vnd.openxmlformats-officedocument.presentationml.template',
		'application/vnd.ms-powerpoint',
		'application/vnd.ms-powerpoint.presentation.macroEnabled.12',
	];

	public function __construct(
		private AppConfig $appConfig,
		private IRootFolder $rootFolder,
		private IURLGenerator $urlGenerator,
		private TokenManager $tokenManager,
		private PermissionManager $permissionManager,
		private UserScopeService $userScopeService,
		private Helper $helper,
		private WopiSrc $wopiSrc,
		private IClientService $clientService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * The persistent link of a file: its internal link, the one the sharing sidebar offers.
	 */
	public function getPersistentLink(File $file): string {
		return $this->urlGenerator->getAbsoluteURL('/index.php/f/' . $file->getId());
	}

	/**
	 * The file id named by a persistent link, or null when the link is not an internal link of
	 * this instance.
	 */
	public function parsePersistentLink(string $link): ?int {
		if ($link === '' || strlen($link) > self::MAX_LINK_LENGTH) {
			return null;
		}

		$parts = parse_url($link);
		if ($parts === false || !isset($parts['host'], $parts['path'])) {
			return null;
		}

		$linkHost = $this->hostOf($parts);
		foreach ($this->ownBases() as [$host, $webroot]) {
			if ($linkHost !== $host) {
				continue;
			}
			if (preg_match('#^' . preg_quote($webroot, '#') . '/(?:index\.php/)?f/(\d+)/?$#', $parts['path'], $matches)) {
				return (int)$matches[1];
			}
		}

		return null;
	}

	public function isPresentation(File $file): bool {
		return in_array($file->getMimeType(), self::PRESENTATION_MIME_TYPES, true);
	}

	/**
	 * Whether the session can turn persistent links into files of its user.
	 */
	public function canResolveRemoteLinks(Wopi $wopi, string $version): bool {
		// Links resolve through the files of a logged in user of this instance.
		if ($wopi->getTokenType() !== Wopi::TOKEN_TYPE_USER || empty($wopi->getEditorUid())) {
			return false;
		}

		// A share link session reaches the document through the share, not the user's files.
		if (!empty($wopi->getShare())) {
			return false;
		}

		// An old version of the document is never edited.
		if ($version !== '0') {
			return false;
		}

		// Collabora Online only uses remote links in a view that can change the document.
		if (!$wopi->getCanwrite()) {
			return false;
		}

		// Direct editing has no file picker.
		return !$wopi->getDirect();
	}

	/**
	 * The file with this id as the user sees it.
	 *
	 * @throws NotFoundException when the user has no file with this id
	 * @throws NotPermittedException when the user may not read the file, or may not take
	 *                               content out of it
	 */
	public function resolveFileForUser(int $fileId, string $userId): File {
		// Group folders apply their access rules to the user set as the current one.
		$this->userScopeService->setUserScope($userId);
		$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);

		if (!($node instanceof File)) {
			throw new NotFoundException('No file with id ' . $fileId . ' for this user');
		}

		if (!$node->isReadable()) {
			throw new NotPermittedException();
		}

		// Inserting slides copies content out of the file, which a share without download and
		// a secure view both forbid.
		$share = $this->helper->getShareFromNode($node);
		$attributes = $share?->getAttributes();
		if ($attributes !== null && $attributes->getAttribute('permissions', 'download') === false) {
			throw new NotPermittedException();
		}

		if ($this->permissionManager->shouldWatermarkByNode($node, $userId, $share)) {
			throw new NotPermittedException();
		}

		return $node;
	}

	/**
	 * The entry that names a file to Collabora Online, with a read only token of the user.
	 * The WOPISrc uses the given base so that it matches the open document.
	 *
	 * @throws \Exception when no token can be created for the user
	 */
	public function buildLinkEntry(File $file, string $editorUid, string $persistentLink, string $base): array {
		$wopi = $this->tokenManager->generateLinkToken($file, $editorUid);

		return [
			'PersistentLink' => $persistentLink,
			'WOPISrc' => $this->wopiSrc->forFile($file->getId(), $base),
			'AccessToken' => $wopi->getToken(),
			'BaseFileName' => $file->getName(),
			'LastModifiedTime' => Helper::toISO8601($file->getMTime()),
		];
	}

	/**
	 * Registers entries with Collabora Online from here, authorized by the access token of the
	 * user for the open document instead of the nonce of one view, so the files are added to
	 * every view this user has of the document. Returns the status Collabora Online answered,
	 * 200 when the files are added.
	 *
	 * @param array[] $entries as built by buildLinkEntry
	 * @throws \Exception when Collabora Online cannot be reached
	 */
	public function registerLinks(string $wopiSrc, #[\SensitiveParameter] string $accessToken, array $entries): int {
		$options = RemoteOptionsService::getDefaultOptions();
		$options['json'] = ['AccessToken' => $accessToken, 'Links' => $entries];
		$options['http_errors'] = false;

		$url = $this->appConfig->getCollaboraUrlInternal() . '/cool/links?WOPISrc=' . rawurlencode($wopiSrc);
		$response = $this->clientService->newClient()->post($url, $options);
		return $response->getStatusCode();
	}

	/**
	 * Answers a linkaccess request of Collabora Online: one entry per persistent link, either
	 * the file with a token of the user or a status. DEFAULTS gets no entry, because no file is
	 * offered from the start.
	 *
	 * @param string[] $persistentLinks
	 */
	public function resolveLinks(Wopi $wopi, File $openFile, array $persistentLinks, string $base): array {
		$links = [];
		foreach ($persistentLinks as $persistentLink) {
			if (!is_string($persistentLink) || $persistentLink === self::DEFAULTS) {
				continue;
			}
			$links[] = $this->resolveLink($wopi, $openFile, $persistentLink, $base);
		}
		return $links;
	}

	/**
	 * Answers every persistent link with a denied status, for a session that cannot resolve
	 * files on behalf of a user.
	 *
	 * @param string[] $persistentLinks
	 */
	public function denyLinks(array $persistentLinks): array {
		$links = [];
		foreach ($persistentLinks as $persistentLink) {
			if (!is_string($persistentLink) || $persistentLink === self::DEFAULTS) {
				continue;
			}
			$links[] = $this->statusEntry($persistentLink, 403);
		}
		return $links;
	}

	private function resolveLink(Wopi $wopi, File $openFile, string $persistentLink, string $base): array {
		$fileId = $this->parsePersistentLink($persistentLink);
		if ($fileId === null) {
			return $this->statusEntry($persistentLink, 404);
		}

		// A presentation cannot be its own source.
		if ($fileId === $openFile->getId()) {
			return $this->statusEntry($persistentLink, 403);
		}

		try {
			$file = $this->resolveFileForUser($fileId, (string)$wopi->getEditorUid());
			if (!$this->isPresentation($file)) {
				return $this->statusEntry($persistentLink, 403);
			}
			return $this->buildLinkEntry($file, (string)$wopi->getEditorUid(), $persistentLink, $base);
		} catch (NotFoundException) {
			return $this->statusEntry($persistentLink, 404);
		} catch (NotPermittedException) {
			return $this->statusEntry($persistentLink, 403);
		} catch (\Exception $e) {
			$this->logger->warning('Failed to resolve a remote link', ['exception' => $e]);
			return $this->statusEntry($persistentLink, 500);
		}
	}

	private function statusEntry(string $persistentLink, int $status): array {
		return [
			'PersistentLink' => $persistentLink,
			'Status' => $status,
		];
	}

	/**
	 * The hosts, with port when one is set, and the web roots under which this instance is
	 * reached.
	 *
	 * @return list<array{string, string}>
	 */
	private function ownBases(): array {
		$bases = [];
		foreach ([$this->urlGenerator->getAbsoluteURL('/'), $this->appConfig->getNextcloudUrl()] as $url) {
			$parts = parse_url($url);
			if ($parts === false || !isset($parts['host'])) {
				continue;
			}
			$bases[] = [$this->hostOf($parts), rtrim($parts['path'] ?? '', '/')];
		}
		return $bases;
	}

	private function hostOf(array $urlParts): string {
		$host = strtolower($urlParts['host']);
		if (isset($urlParts['port'])) {
			$host .= ':' . $urlParts['port'];
		}
		return $host;
	}
}

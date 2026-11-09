<?php

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Controller;

use OCA\Files_Versions\Versions\IVersionManager;
use OCA\Richdocuments\AppConfig;
use OCA\Richdocuments\AppInfo\Application;
use OCA\Richdocuments\Controller\Attribute\RestrictToWopiServer;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Db\WopiMapper;
use OCA\Richdocuments\Events\DocumentOpenedEvent;
use OCA\Richdocuments\Exceptions\ExpiredTokenException;
use OCA\Richdocuments\Exceptions\UnknownTokenException;
use OCA\Richdocuments\Helper;
use OCA\Richdocuments\Middleware\WOPIMiddleware;
use OCA\Richdocuments\PermissionManager;
use OCA\Richdocuments\Service\AuditService;
use OCA\Richdocuments\Service\CapabilitiesService;
use OCA\Richdocuments\Service\FederationService;
use OCA\Richdocuments\Service\RemoteLinkService;
use OCA\Richdocuments\Service\SettingsService;
use OCA\Richdocuments\Service\UserScopeService;
use OCA\Richdocuments\Service\WopiRateLimitService;
use OCA\Richdocuments\TaskProcessingManager;
use OCA\Richdocuments\TemplateManager;
use OCA\Richdocuments\TokenManager;
use OCA\Richdocuments\WOPI\SettingsType;
use OCA\Richdocuments\WOPI\SettingsUrl;
use OCA\Richdocuments\WOPI\WopiSrc;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\AppFramework\QueryException;
use OCP\Constants;
use OCP\Contacts\IManager as IContactsManager;
use OCP\Defaults;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudIdManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\GenericFileException;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\NoLockProviderException;
use OCP\Files\Lock\OwnerLockedException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Lock\LockedException;
use OCP\PreConditionNotMetException;
use OCP\Security\RateLimiting\IRateLimitExceededException;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;

#[RestrictToWopiServer]
class WopiController extends Controller {
	// Signifies COOL that document has been changed externally in this storage
	public const COOL_STATUS_DOC_CHANGED = 1010;

	public const WOPI_AVATAR_SIZE = 64;

	/**
	 * The settings iframe runs inside an editor session, so its document token is accepted next to
	 * a settings token.
	 */
	private const array SETTINGS_TOKEN_TYPES = [Wopi::TOKEN_TYPE_SETTING_AUTH, Wopi::TOKEN_TYPE_USER];

	public function __construct(
		$appName,
		IRequest $request,
		private readonly IRootFolder $rootFolder,
		private readonly IURLGenerator $urlGenerator,
		private readonly IConfig $config,
		private readonly AppConfig $appConfig,
		private readonly TokenManager $tokenManager,
		private readonly PermissionManager $permissionManager,
		private readonly IUserManager $userManager,
		private readonly WopiMapper $wopiMapper,
		private readonly LoggerInterface $logger,
		private readonly TemplateManager $templateManager,
		private readonly IShareManager $shareManager,
		private readonly UserScopeService $userScopeService,
		private readonly FederationService $federationService,
		private readonly IEncryptionManager $encryptionManager,
		private readonly IGroupManager $groupManager,
		private readonly ILockManager $lockManager,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly AuditService $auditService,
		private readonly TaskProcessingManager $taskProcessingManager,
		private readonly SettingsService $settingsService,
		private readonly CapabilitiesService $capabilitiesService,
		private readonly Helper $helper,
		private readonly WopiRateLimitService $wopiRateLimitService,
		private readonly WOPIMiddleware $wopiMiddleware,
		private readonly RemoteLinkService $remoteLinkService,
		private readonly WopiSrc $wopiSrc,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Returns general info about a file.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: 'wopi/files/{fileId}')]
	public function checkFileInfo(
		string $fileId,
		#[\SensitiveParameter]
		string $access_token,
	): JSONResponse {
		try {
			[$fileId, , $version] = Helper::parseFileId($fileId);

			$wopi = $this->getWopi($access_token);
			$file = $this->getFileForWopiToken($wopi);
			if (!($file instanceof File)) {
				throw new NotFoundException('No valid file found for ' . $fileId);
			}
		} catch (NotFoundException|UnknownTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		} catch (ExpiredTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		if ($wopi->isGuest()) {
			try {
				$this->wopiRateLimitService->registerRequest($wopi, 'checkFileInfo');
			} catch (IRateLimitExceededException $e) {
				$this->logger->warning('WOPI checkFileInfo rate limit exceeded for token {wopiId} from {remoteAddress}', [
					'wopiId' => $wopi->getId(),
					'remoteAddress' => $this->request->getRemoteAddress(),
				]);
				return new JSONResponse([], Http::STATUS_TOO_MANY_REQUESTS);
			}
		}

		$isPublic = empty($wopi->getEditorUid());
		$isVersion = $version !== '0';
		if ($isPublic && $isVersion) {
			$this->logger->debug(
				'Version access with public link is not allowed',
				[
					'fileId' => $fileId,
					'version' => $version
				],
			);

			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		$guestUserId = 'Guest-' . \OCP\Server::get(\OCP\Security\ISecureRandom::class)->generate(8);
		$user = $this->userManager->get($wopi->getEditorUid());
		$userDisplayName = $user !== null && !$isPublic ? $user->getDisplayName() : $wopi->getGuestDisplayname();
		$isSmartPickerEnabled = (bool)$wopi->getCanwrite() && !$isPublic && !$wopi->getDirect();
		$isTaskProcessingEnabled = $isSmartPickerEnabled && $this->taskProcessingManager->isTaskProcessingEnabled();
		// Remote links resolve files through the folder of a logged in user, so only a user
		// session of the current version qualifies. Direct editing has no file picker. The mime
		// type check keeps the linkaccess request away from every view of a text or sheet.
		$supportsRemoteLinks = $this->canResolveRemoteLinks($wopi, $version)
			&& $this->capabilitiesService->hasSlideImportSupport()
			&& $this->remoteLinkService->isPresentation($file);

		$hasWatermark = $this->hasWatermark($wopi, $file);
		$isSecureView = $wopi->getHideDownload() || $hasWatermark;

		// If the file is locked manually by a user we want to open it read only for all others
		$canWriteThroughLock = true;
		try {
			$locks = $this->lockManager->getLocks($wopi->getFileid());
			$canWriteThroughLock = count($locks) > 0 && $locks[0]->getType() === ILock::TYPE_USER && $locks[0]->getOwner() !== $wopi->getEditorUid() ? false : true;
		} catch (NoLockProviderException|PreConditionNotMetException) {
		}

		$userId = !$isPublic ? $wopi->getEditorUid() : $guestUserId;

		$response = [
			'BaseFileName' => $file->getName(),
			'Size' => $file->getSize(),
			'Version' => $version,
			'UserId' => $userId,
			'OwnerId' => $wopi->getOwnerUid(),
			'UserFriendlyName' => $userDisplayName,
			'UserExtraInfo' => [],
			'UserPrivateInfo' => [],
			'UserCanWrite' => $canWriteThroughLock && (bool)$wopi->getCanwrite(),
			'UserCanNotWriteRelative' => $this->userCannotWriteRelative($wopi, $isSecureView),
			'PostMessageOrigin' => $wopi->getServerHost(),
			'LastModifiedTime' => Helper::toISO8601($file->getMTime()),
			'SupportsRename' => !$isVersion && !$wopi->isRemoteToken(),
			'UserCanRename' => !$isPublic && !$isVersion && !$wopi->isRemoteToken(),
			'EnableInsertRemoteImage' => !$isPublic,
			'EnableInsertRemoteFile' => !$isPublic,
			'EnableShare' => !$isVersion && !$isPublic,
			'HideUserList' => '',
			'EnableOwnerTermination' => $wopi->getCanwrite() && !$isPublic,
			'DisablePrint' => $isSecureView,
			'DisableExport' => $isSecureView,
			'DisableCopy' => $isSecureView,
			'HideExportOption' => $isSecureView,
			'HidePrintOption' => $isSecureView,
			'DownloadAsPostMessage' => $wopi->getDirect(),
			'SupportsLocks' => $this->lockManager->isLockProviderAvailable(),
			'IsUserLocked' => $this->permissionManager->userIsFeatureLocked($wopi->getEditorUid()),
			'EnableRemoteLinkPicker' => $isSmartPickerEnabled,
			'EnableRemoteAIContent' => $isTaskProcessingEnabled,
			'SupportsLinkAccess' => $supportsRemoteLinks,
			'HasContentRange' => true,
			'ServerPrivateInfo' => [],
		];

		if ($this->capabilitiesService->hasSettingIframeSupport()) {
			// Bind the settings token to the real editor, which is empty for a public session, so
			// that it cannot be used for anything stored per user.
			$token = $this->generateSettingToken($wopi->getEditorUid() ?? '');
			if (!$isPublic) {
				$response['UserSettings'] = $this->generateSettings($token, 'userconfig', $userId);
			}
			$response['SharedSettings'] = $this->generateSettings($token, 'systemconfig');
		}

		$enableZotero = $this->config->getAppValue(Application::APPNAME, 'zoteroEnabled', 'yes') === 'yes';
		if (!$isPublic && $enableZotero) {
			$zoteroAPIKey = $this->config->getUserValue($wopi->getEditorUid(), 'richdocuments', 'zoteroAPIKey', '');
			$response['UserPrivateInfo']['ZoteroAPIKey'] = $zoteroAPIKey;
		}
		$enableDocumentSigning = $this->config->getAppValue(Application::APPNAME, 'documentSigningEnabled', 'yes') === 'yes';
		if (!$isPublic && $enableDocumentSigning) {
			$documentSigningCert = $this->config->getUserValue($wopi->getEditorUid(), 'richdocuments', 'documentSigningCert', '');
			$response['UserPrivateInfo']['SignatureCert'] = $documentSigningCert;
			$documentSigningKey = $this->config->getUserValue($wopi->getEditorUid(), 'richdocuments', 'documentSigningKey', '');
			$response['UserPrivateInfo']['SignatureKey'] = $documentSigningKey;
			$documentSigningCa = $this->config->getUserValue($wopi->getEditorUid(), 'richdocuments', 'documentSigningCa', '');
			$response['UserPrivateInfo']['SignatureCa'] = $documentSigningCa;

			$eSignatureBaseUrl = $this->config->getAppValue(Application::APPNAME, 'esignature_base_url');
			$eSignatureClientId = $this->config->getAppValue(Application::APPNAME, 'esignature_client_id');
			$eSignatureSecret = $this->config->getAppValue(Application::APPNAME, 'esignature_secret');
			if ($eSignatureBaseUrl === '' && $eSignatureClientId !== '' && $eSignatureSecret !== '') {
				// If the client ID & secret is set, then assume a production base URL.
				$eSignatureBaseUrl = 'https://id.eideasy.com';
			}

			$hasESignatureSettings = $eSignatureBaseUrl !== '' || $eSignatureClientId !== '' || $eSignatureSecret !== '';

			// The electronic signature settings are instance wide admin credentials that
			// Collabora consumes server side, so they must only be handed to a request
			// that could be proven to come from Collabora. Access tokens are no such
			// proof, as the same token is handed to the browser to load the document.
			if ($hasESignatureSettings && !$this->wopiMiddleware->isTrustedWopiServer()) {
				$this->logger->warning('Not sending the electronic signature settings as the request could not be verified to originate from the Collabora server. Generate a WOPI proof key on the Collabora server or configure the WOPI allow list.');
			} elseif ($hasESignatureSettings) {
				if ($eSignatureBaseUrl !== '') {
					$response['ServerPrivateInfo']['ESignatureBaseUrl'] = $eSignatureBaseUrl;
				}
				if ($eSignatureClientId !== '') {
					$response['ServerPrivateInfo']['ESignatureClientId'] = $eSignatureClientId;
				}
				if ($eSignatureSecret !== '') {
					$response['ServerPrivateInfo']['ESignatureSecret'] = $eSignatureSecret;
				}
			}
		}
		if ($wopi->hasTemplateId()) {
			$response['TemplateSource'] = $this->getWopiUrlForTemplate($wopi);
		}

		if ($hasWatermark) {
			$email = $user !== null && !$isPublic ? $user->getEMailAddress() : '';
			$currentDateTime = new \DateTime(
				'now',
				new \DateTimeZone($this->config->getSystemValueString('default_timezone', 'UTC'))
			);
			$replacements = [
				'userId' => $wopi->getEditorUid(),
				'date' => $currentDateTime->format('Y-m-d H:i:s'),
				'themingName' => \OCP\Server::get(Defaults::class)->getName(),
				'userDisplayName' => $userDisplayName,
				'email' => $email,
			];
			$watermarkTemplate = $this->appConfig->getAppValue('watermark_text');
			$response['WatermarkText'] = preg_replace_callback('/{(.+?)}/', fn ($matches) => $replacements[$matches[1]], $watermarkTemplate);
		}

		$user = $this->userManager->get($wopi->getEditorUid());
		if ($user !== null) {
			$response['UserExtraInfo']['avatar'] = $this->urlGenerator->linkToRouteAbsolute('core.avatar.getAvatar', ['userId' => $wopi->getEditorUid(), 'size' => self::WOPI_AVATAR_SIZE]);
			if ($this->groupManager->isAdmin($wopi->getEditorUid())) {
				$response['UserExtraInfo']['is_admin'] = true; // DEPRECATED
				$response['IsAdminUser'] = true;
			} else {
				$response['UserExtraInfo']['is_admin'] = false; // DEPRECATED
				$response['IsAdminUser'] = false;
			}
		} else {
			$response['UserExtraInfo']['avatar'] = $this->urlGenerator->linkToRouteAbsolute('core.GuestAvatar.getAvatar', ['guestName' => urlencode($wopi->getGuestDisplayname()), 'size' => self::WOPI_AVATAR_SIZE]);
			$response['UserExtraInfo']['is_admin'] = false; // DEPRECATED
			$response['IsAdminUser'] = false;
		}

		if ($isPublic) {
			$response['UserExtraInfo']['is_guest'] = true; // DEPRECATED
			$response['IsAnonymousUser'] = true;
		} else {
			$response['IsAnonymousUser'] = false;
		}

		if ($wopi->isRemoteToken()) {
			$response = $this->setFederationFileInfo($wopi, $response);
		}

		$response = array_merge($response, $this->appConfig->getWopiOverride());

		$this->eventDispatcher->dispatchTyped(new DocumentOpenedEvent(
			$user?->getUID(),
			$file
		));

		return new JSONResponse($response);
	}

	private function setFederationFileInfo(Wopi $wopi, array $response): array {
		$response['UserId'] = 'Guest-' . \OCP\Server::get(\OCP\Security\ISecureRandom::class)->generate(8);

		if ($wopi->getTokenType() === Wopi::TOKEN_TYPE_REMOTE_USER) {
			$remoteUserId = $wopi->getGuestDisplayname();
			$cloudID = \OCP\Server::get(ICloudIdManager::class)->resolveCloudId($remoteUserId);
			$response['UserId'] = $cloudID->getDisplayId();
			$response['UserFriendlyName'] = $cloudID->getDisplayId();
			$response['UserExtraInfo']['avatar'] = $this->urlGenerator->linkToRouteAbsolute('core.avatar.getAvatar', ['userId' => explode('@', $remoteUserId)[0], 'size' => self::WOPI_AVATAR_SIZE]);
			$cleanCloudId = str_replace(['http://', 'https://'], '', $cloudID->getId());
			$addressBookEntries = \OCP\Server::get(IContactsManager::class)->search($cleanCloudId, ['CLOUD']);
			foreach ($addressBookEntries as $entry) {
				if (isset($entry['CLOUD'])) {
					foreach ($entry['CLOUD'] as $cloudID) {
						if ($cloudID === $cleanCloudId) {
							$response['UserFriendlyName'] = $entry['FN'];
							break;
						}
					}
				}
			}
		}

		$initiator = $this->federationService->getRemoteFileDetails($wopi->getRemoteServer(), $wopi->getRemoteServerToken());
		if ($initiator === null) {
			return $response;
		}

		$response['UserFriendlyName'] = $this->tokenManager->prepareGuestName($initiator->getGuestDisplayname());
		if ($initiator->hasTemplateId()) {
			$templateUrl = $wopi->getRemoteServer() . '/index.php/apps/richdocuments/wopi/template/' . $initiator->getTemplateId() . '?access_token=' . $initiator->getToken();
			$response['TemplateSource'] = $templateUrl;
		}
		if ($wopi->getTokenType() === Wopi::TOKEN_TYPE_REMOTE_USER || ($wopi->getTokenType() === Wopi::TOKEN_TYPE_REMOTE_GUEST && $initiator->getEditorUid())) {
			$response['UserExtraInfo']['avatar'] = $wopi->getRemoteServer() . '/index.php/avatar/' . $initiator->getEditorUid() . '/' . self::WOPI_AVATAR_SIZE;
		}

		return $response;
	}

	/**
	 * Given an access token and a fileId, returns the contents of the file.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: 'wopi/files/{fileId}/contents')]
	public function getFile(
		string $fileId,
		#[\SensitiveParameter]
		string $access_token,
	): JSONResponse|StreamResponse|Http\Response {
		[$fileId, , $version] = Helper::parseFileId($fileId);

		try {
			$wopi = $this->getWopi($access_token);
		} catch (UnknownTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		} catch (ExpiredTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		if ($wopi->isGuest()) {
			try {
				$this->wopiRateLimitService->registerRequest($wopi, 'getFile');
			} catch (IRateLimitExceededException $e) {
				$this->logger->warning('WOPI getFile rate limit exceeded for token {wopiId} from {remoteAddress}', [
					'wopiId' => $wopi->getId(),
					'remoteAddress' => $this->request->getRemoteAddress(),
				]);
				return new JSONResponse([], Http::STATUS_TOO_MANY_REQUESTS);
			}
		}

		if ((int)$fileId !== $wopi->getFileid()) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		try {
			/** @var File $file */
			$file = $this->getFileForWopiToken($wopi);

			if ($file instanceof File && $this->isSecureView($wopi, $file) && !$this->mayReadSecureViewContents()) {
				return new JSONResponse([], Http::STATUS_FORBIDDEN);
			}

			\OC_User::setIncognitoMode(true);
			if ($version !== '0') {
				if (empty($wopi->getEditorUid())) {
					$this->logger->debug(
						'Version access with public link is not allowed',
						[
							'fileId' => $fileId,
							'version' => $version
						],
					);

					return new JSONResponse([], Http::STATUS_FORBIDDEN);
				}

				$versionManager = \OCP\Server::get(IVersionManager::class);
				$info = $versionManager->getVersionFile($this->userManager->get($wopi->getUserForFileAccess()), $file, $version);
				if ($info->getSize() === 0) {
					$response = new Http\Response();
				} else {
					$response = new StreamResponse($info->fopen('rb'));
				}
			} else {
				if ($file->getSize() === 0) {
					$response = new Http\Response();
				} else {

					$filesize = $file->getSize();
					if ($this->request->getHeader('Range')) {
						preg_match('/bytes=(\d+)-(\d+)?/', $this->request->getHeader('Range'), $matches);

						$offset = intval($matches[1] ?? 0);
						$length = intval($matches[2] ?? 0) - $offset + 1;
						if ($length <= 0) {
							$length = (int)$filesize - $offset;
						}

						$fp = $file->fopen('rb');
						$rangeStream = fopen('php://temp', 'w+b');
						stream_copy_to_stream($fp, $rangeStream, (int)$length, $offset);
						fclose($fp);

						fseek($rangeStream, 0);
						$response = new StreamResponse($rangeStream);
						$response->addHeader('Accept-Ranges', 'bytes');
						$response->addHeader('Content-Length', (string)$filesize);
						$response->setStatus(Http::STATUS_PARTIAL_CONTENT);

						$blockSize = ($offset + $length);
						$response->addHeader('Content-Range', "bytes $offset-$blockSize/$filesize");
					} else {
						$response = new StreamResponse($file->fopen('rb'));
					}
				}
			}
			$response->addHeader('Content-Disposition', 'attachment');
			$response->addHeader('Content-Type', 'application/octet-stream');
			return $response;
		} catch (\Exception $e) {
			$this->logger->error('getFile failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		} catch (NotFoundExceptionInterface|ContainerExceptionInterface $e) {
			$this->logger->error('Version manager could not be found when trying to restore file. Versioning app disabled?: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: 'wopi/settings')]
	public function getSettings(
		string $type,
		#[\SensitiveParameter]
		string $access_token,
	): JSONResponse {
		try {
			$wopi = $this->wopiMapper->getWopiForToken($access_token);
			$this->permissionManager->assertSettingsAccess($wopi, SettingsType::tryFrom($type), self::SETTINGS_TOKEN_TYPES);

			$userConfig = $this->settingsService->generateSettingsConfig($type, $wopi->getEditorUid() ?? '');
			return new JSONResponse($userConfig, Http::STATUS_OK);
		} catch (UnknownTokenException|ExpiredTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => 'Invalid type parameter'], Http::STATUS_BAD_REQUEST);
		} catch (NotPermittedException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Not permitted'], Http::STATUS_FORBIDDEN);
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Internal Server Error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'POST', url: 'wopi/settings/upload')]
	public function uploadSettingsFile(
		string $fileId,
		#[\SensitiveParameter]
		string $access_token,
	): JSONResponse {
		try {
			$wopi = $this->wopiMapper->getWopiForToken($access_token);
			// Use the fileId as a file path URL (e.g., "/settings/systemconfig/wordbook/en_US%20(1).dic")
			$settingsUrl = new SettingsUrl($fileId);
			$this->permissionManager->assertSettingsWriteAccess($wopi, $settingsUrl->getSettingsType(), self::SETTINGS_TOKEN_TYPES);

			$content = fopen('php://input', 'rb');
			if (!$content) {
				throw new \Exception('Failed to read input stream.');
			}

			$fileContent = stream_get_contents($content);
			fclose($content);

			$result = $this->settingsService->uploadFile($settingsUrl, $fileContent, $wopi->getEditorUid() ?? '');

			$this->auditService->log(
				'richdocuments.settings_file.uploaded',
				'Collabora settings file "%s" was uploaded to category "%s" of type "%s" by "%s"',
				[
					'name' => $settingsUrl->getFileName(),
					'category' => $settingsUrl->getCategory(),
					'type' => $settingsUrl->getType(),
					'user' => $wopi->getEditorUid() ?? '',
				],
			);

			return new JSONResponse([
				'status' => 'success',
				'filename' => $settingsUrl->getFileName(),
				'details' => $result,
			], Http::STATUS_OK);

		} catch (UnknownTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Invalid token'], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => 'Invalid settings path'], Http::STATUS_BAD_REQUEST);
		} catch (NotPermittedException $e) {
			return new JSONResponse(['error' => 'Not permitted'], Http::STATUS_FORBIDDEN);
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'DELETE', url: 'wopi/settings')]
	public function deleteSettingsFile(
		string $fileId,
		#[\SensitiveParameter]
		string $access_token,
	): JSONResponse {
		try {
			$wopi = $this->wopiMapper->getWopiForToken($access_token);
			// Parse the dynamic file path from `fileId`, e.g. "/settings/systemconfig/wordbook/en_US (1).dic"
			$settingsUrl = new SettingsUrl($fileId);
			$this->permissionManager->assertSettingsWriteAccess($wopi, $settingsUrl->getSettingsType(), self::SETTINGS_TOKEN_TYPES);

			$type = $settingsUrl->getType();
			$category = $settingsUrl->getCategory();
			$fileName = $settingsUrl->getFileName();

			$this->settingsService->deleteSettingsFile($type, $category, $fileName, $wopi->getEditorUid() ?? '');

			$this->auditService->log(
				'richdocuments.settings_file.deleted',
				'Collabora settings file "%s" was deleted from category "%s" of type "%s" by "%s"',
				[
					'name' => $fileName,
					'category' => $category,
					'type' => $type,
					'user' => $wopi->getEditorUid() ?? '',
				],
			);

			return new JSONResponse([
				'status' => 'success',
				'message' => "File '$fileName' deleted from '$category' of type '$type'."
			], Http::STATUS_OK);
		} catch (UnknownTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Invalid token'], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => 'Invalid settings path'], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return new JSONResponse(['error' => 'File not found'], Http::STATUS_NOT_FOUND);
		} catch (NotPermittedException $e) {
			return new JSONResponse(['error' => 'Not permitted'], Http::STATUS_FORBIDDEN);
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Internal Server Error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Implements WOPI File contents operation `PutFile`.
	 *
	 * https://learn.microsoft.com/en-us/microsoft-365/cloud-storage-partner-program/rest/files/putfile
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'POST', url: 'wopi/files/{fileId}/contents')]
	public function putFile(
		string $fileId,
		#[\SensitiveParameter]
		string $access_token,
	): JSONResponse {
		[$fileId, , ] = Helper::parseFileId($fileId);

		try {
			$wopi = $this->getWopi($access_token);
		} catch (UnknownTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		} catch (ExpiredTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		if (!$wopi->getCanwrite()) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		if (!$this->encryptionManager->isEnabled() || $this->isMasterKeyEnabled()) {
			// Set the user to register the change under his name
			$this->userScopeService->setUserScope($wopi->getEditorUid());
			$this->userScopeService->setFilesystemScope($wopi->getUserForFileAccess());
		} else {
			// Per-user encryption is enabled so that collabora isn't able to store the file by using the
			// user's private key. Because of that we have to use the incognito mode for writing the file.
			\OC_User::setIncognitoMode(true);
		}

		// A guest has no account the change could be attributed to, so the name they
		// picked when opening the document is used instead
		$guestDisplayname = $wopi->getGuestDisplayname();
		if ($wopi->isGuest() && $guestDisplayname !== null && $guestDisplayname !== '') {
			$this->userScopeService->setActivityActor($guestDisplayname);
		}

		try {
			$file = $this->getFileForWopiToken($wopi);
			$wopiHeaderTime = $this->request->getHeader('X-COOL-WOPI-Timestamp');

			if (!empty($wopiHeaderTime) && $wopiHeaderTime !== Helper::toISO8601($file->getMTime() ?? 0)) {
				$this->logger->debug('Document timestamp mismatch ! WOPI client says mtime {headerTime} but storage says {storageTime}', [
					'headerTime' => $wopiHeaderTime,
					'storageTime' => Helper::toISO8601($file->getMTime() ?? 0)
				]);
				// Tell WOPI client about this conflict.
				return new JSONResponse(['COOLStatusCode' => self::COOL_STATUS_DOC_CHANGED], Http::STATUS_CONFLICT);
			}

			$content = fopen('php://input', 'rb');

			$freespace = (int)$file->getStorage()->free_space($file->getInternalPath());
			$contentLength = (int)$this->request->getHeader('Content-Length');

			try {
				if ($freespace >= 0 && $contentLength > $freespace) {
					throw new \Exception('Not enough storage');
				}
				$this->wrappedFilesystemOperation($file, fn () => $file->putContent($content));
			} catch (LockedException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				// The file is locked by another operation and we wrote nothing.
				// Report it as such, so the client can retry rather than treat
				// this as a server fault or as a change behind its back.
				return new JSONResponse(['message' => 'File locked'], Http::STATUS_LOCKED);
			}

			if ($wopi->hasTemplateId()) {
				$wopi->setTemplateId(null);
				$this->wopiMapper->update($wopi);
			}
			return new JSONResponse(['LastModifiedTime' => Helper::toISO8601($file->getMTime())]);
		} catch (NotFoundException $e) {
			$this->logger->warning($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Given an access token and a fileId, replaces the files with the request body.
	 * Expects a valid token in access_token parameter.
	 * Just actually routes to the PutFile, the implementation of PutFile
	 * handles both saving and saving as.* Given an access token and a fileId, replaces the files with the request body.
	 *
	 * FIXME Cleanup this code as is a lot of shared logic between putFile and putRelativeFile
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'POST', url: 'wopi/files/{fileId}')]
	public function postFile(
		string $fileId,
		#[\SensitiveParameter]
		string $access_token,
	): JSONResponse {
		try {
			$wopiOverride = $this->request->getHeader('X-WOPI-Override');
			$wopiLock = $this->request->getHeader('X-WOPI-Lock');
			[$fileId, , ] = Helper::parseFileId($fileId);
			$wopi = $this->getWopi($access_token);
			if ((int)$fileId !== $wopi->getFileid()) {
				return new JSONResponse([], Http::STATUS_FORBIDDEN);
			}
		} catch (UnknownTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		} catch (ExpiredTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		if (!$wopi->getCanwrite()) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		switch ($wopiOverride) {
			case 'LOCK':
				return $this->lock($wopi, $wopiLock);
			case 'UNLOCK':
				return $this->unlock($wopi, $wopiLock);
			case 'REFRESH_LOCK':
				return $this->refreshLock($wopi, $wopiLock);
			case 'GET_LOCK':
				return $this->getLock($wopi);
			case 'RENAME_FILE': //FIXME: Move to function
			default:
				break; //FIXME: Move to function and add error for unsupported method
		}

		$isRenameFile = ($this->request->getHeader('X-WOPI-Override') === 'RENAME_FILE');

		// Unless the editor is empty (public link) we modify the files as the current editor
		$editor = $wopi->getEditorUid();
		$isPublic = $editor === null && !$wopi->isRemoteToken();
		if ($isPublic) {
			$editor = $wopi->getOwnerUid();
		}

		try {
			// the new file needs to be installed in the current user dir
			$userFolder = $this->rootFolder->getUserFolder($editor);

			if ($isRenameFile) {
				// the new file needs to be installed in the current user dir
				$file = $this->getFileForWopiToken($wopi);

				$suggested = $this->request->getHeader('X-WOPI-RequestedName');
				$suggested = mb_convert_encoding($suggested, 'utf-8', 'utf-7') . '.' . $file->getExtension();

				$path = $this->normalizePath($suggested, dirname($file->getPath()));

				if ($path === '') {
					return new JSONResponse([
						'status' => 'error',
						'message' => 'Cannot rename the file'
					]);
				}

				// create the folder first
				if (!$this->rootFolder->nodeExists(dirname($path))) {
					$this->rootFolder->newFolder(dirname($path));
				}

				// create a unique new file
				$path = $this->rootFolder->getNonExistingName($path);
				$this->lockManager->runInScope(new LockContext(
					$file,
					ILock::TYPE_APP,
					Application::APPNAME
				), function () use (&$file, $path): void {
					$file = $file->move($path);
				});
			} else {
				$file = $this->getFileForWopiToken($wopi);

				// Enforce the same restriction we advertise as UserCanNotWriteRelative in
				// checkFileInfo: PutRelativeFile ("Save As") must be rejected for public links,
				// hidden-download and remote tokens, and secure view. The client hides the UI
				// action in these cases, but we must not rely on it doing so.
				if ($this->userCannotWriteRelative($wopi, $this->isSecureView($wopi, $file))) {
					return new JSONResponse([], Http::STATUS_FORBIDDEN);
				}

				$suggested = $this->request->getHeader('X-WOPI-SuggestedTarget');
				$suggested = mb_convert_encoding($suggested, 'utf-8', 'utf-7');

				$parent = $isPublic ? dirname($file->getPath()) : $userFolder->getPath();
				$path = $this->normalizePath($suggested, $parent);

				// create the folder first
				if (!$this->rootFolder->nodeExists(dirname($path))) {
					$this->rootFolder->newFolder(dirname($path));
				}

				// create a unique new file
				$path = $this->rootFolder->getNonExistingName($path);
				$file = $this->rootFolder->newFile($path);
			}

			$content = fopen('php://input', 'rb');
			// Set the user to register the change under his name
			$this->userScopeService->setUserScope($editor);
			$this->userScopeService->setFilesystemScope($editor);

			try {
				$this->wrappedFilesystemOperation($this->getFileForWopiToken($wopi), fn () => $file->putContent($content));
			} catch (LockedException) {
				// As in putFile(): nothing was written, so this is not a server fault.
				return new JSONResponse(['message' => 'File locked'], Http::STATUS_LOCKED);
			}

			// epub is exception (can be uploaded but not opened so don't try to get access token)
			if ($file->getMimeType() == 'application/epub+zip') {
				return new JSONResponse(['Name' => $file->getName()], Http::STATUS_OK);
			}

			// generate a token for the new file (the user still has to be
			// logged in)
			$wopi = $this->tokenManager->generateWopiToken((string)$file->getId(), $wopi->getShare(), $wopi->getEditorUid(), $wopi->getDirect());

			return new JSONResponse(['Name' => $file->getName(), 'Url' => $this->getWopiUrlForFile($wopi, $file)], Http::STATUS_OK);
		} catch (NotFoundException $e) {
			$this->logger->warning($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function normalizePath(string $path, ?string $parent = null): string {
		$path = str_starts_with($path, '/') ? $path : '/' . $path;
		$parent = is_null($parent) ? '' : rtrim($parent, '/');

		return $parent . $path;
	}

	private function lock(Wopi $wopi, string $lock): JSONResponse {
		try {
			$lock = $this->lockManager->lock(new LockContext(
				$this->getFileForWopiToken($wopi),
				ILock::TYPE_APP,
				Application::APPNAME
			));
			return new JSONResponse();
		} catch (NoLockProviderException|PreConditionNotMetException) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		} catch (OwnerLockedException $e) {
			// If a file is manually locked by a user we want to all this user to still perform a WOPI lock and write
			if ($e->getLock()->getType() === ILock::TYPE_USER && $e->getLock()->getOwner() === $wopi->getEditorUid()) {
				return new JSONResponse();
			}

			return new JSONResponse([], Http::STATUS_LOCKED);
		} catch (\Exception) {
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function unlock(Wopi $wopi, string $lock): JSONResponse {
		try {
			$this->lockManager->unlock(new LockContext(
				$this->getFileForWopiToken($wopi),
				ILock::TYPE_APP,
				Application::APPNAME
			));
			return new JSONResponse();
		} catch (NoLockProviderException|PreConditionNotMetException) {
			$locks = $this->lockManager->getLocks($wopi->getFileid());
			$canWriteThroughLock = count($locks) > 0 && $locks[0]->getType() === ILock::TYPE_USER && $locks[0]->getOwner() !== $wopi->getEditorUid() ? false : true;
			if ($canWriteThroughLock) {
				return new JSONResponse();
			}
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		} catch (\Exception) {
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function refreshLock(Wopi $wopi, string $lock): JSONResponse {
		try {
			$lock = $this->lockManager->lock(new LockContext(
				$this->getFileForWopiToken($wopi),
				ILock::TYPE_APP,
				Application::APPNAME
			));
			return new JSONResponse();
		} catch (NoLockProviderException|PreConditionNotMetException) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		} catch (OwnerLockedException) {
			return new JSONResponse([], Http::STATUS_LOCKED);
		} catch (\Exception) {
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function getLock(Wopi $wopi): JSONResponse {
		$locks = $this->lockManager->getLocks($wopi->getFileid());
		return new JSONResponse();
	}

	/**
	 * @throws NotFoundException
	 * @throws GenericFileException
	 * @throws LockedException
	 * @throws ShareNotFound
	 */
	protected function wrappedFilesystemOperation(File $openedFile, callable $filesystemOperation): void {
		$retryOperation = function () use ($filesystemOperation): void {
			$this->retryOperation($filesystemOperation);
		};
		try {
			$this->lockManager->runInScope(new LockContext(
				$openedFile,
				ILock::TYPE_APP,
				Application::APPNAME
			), $retryOperation);
		} catch (NoLockProviderException) {
			$retryOperation();
		}
	}

	/**
	 * Retry operation if a LockedException occurred
	 * Other exceptions will still be thrown
	 * @throws LockedException
	 * @throws GenericFileException
	 */
	private function retryOperation(callable $operation): void {
		for ($i = 0; $i < 5; $i++) {
			try {
				if ($operation() !== false) {
					return;
				}
			} catch (LockedException $e) {
				if ($i === 4) {
					throw $e;
				}
				usleep(500000);
			}
		}
		throw new GenericFileException('Operation failed after multiple retries');
	}

	/**
	 * @throws UnknownTokenException
	 * @throws ExpiredTokenException
	 */
	private function getWopi(
		#[\SensitiveParameter]
		string $accessToken,
	): Wopi {
		return $this->wopiMiddleware->getValidatedWopi($accessToken)
			?? $this->wopiMapper->getWopiForToken($accessToken);
	}

	/**
	 * @return File|Folder|Node|null
	 * @throws NotFoundException
	 * @throws ShareNotFound
	 */
	private function getFileForWopiToken(Wopi $wopi) {
		if (!empty($wopi->getShare())) {
			$share = $this->shareManager->getShareByToken($wopi->getShare());
			$node = $share->getNode();

			if ($node instanceof File) {
				return $node;
			}

			if ($node instanceof Folder) {
				return $node->getFirstNodeById($wopi->getFileid());
			}
		}

		// Group folders requires an active user to be set in order to apply the proper acl permissions as for anonymous requests it requires share permissions for read access
		// https://github.com/nextcloud/groupfolders/blob/e281b1e4514cf7ef4fb2513fb8d8e433b1727eb6/lib/Mount/MountProvider.php#L169
		$this->userScopeService->setUserScope($wopi->getEditorUid());
		// Unless the editor is empty (public link) we modify the files as the current editor
		// TODO: add related share token to the wopi table so we can obtain the
		$userFolder = $this->rootFolder->getUserFolder($wopi->getUserForFileAccess());
		$files = $userFolder->getById($wopi->getFileid());

		if (count($files) === 0) {
			throw new NotFoundException('No valid file found for wopi token');
		}

		// Workaround to always open files with edit permissions if multiple occurrences of
		// the same file id are in the user home, ideally we should also track the path of the file when opening
		usort($files, fn (Node $a, Node $b): int => ($b->getPermissions() & Constants::PERMISSION_UPDATE) <=> ($a->getPermissions() & Constants::PERMISSION_UPDATE));

		return array_shift($files);
	}

	/**
	 * Whether the token holder may edit the file but must not create relative
	 * (new) files from it via PutRelativeFile ("Save As"). This is the value
	 * advertised as UserCanNotWriteRelative in checkFileInfo and enforced on the
	 * PutRelativeFile endpoint so the two never disagree.
	 */
	private function userCannotWriteRelative(Wopi $wopi, bool $isSecureView): bool {
		return empty($wopi->getEditorUid())
			|| $wopi->isRemoteToken()
			|| $isSecureView;
	}

	/**
	 * The restriction that checkFileInfo advertises as DisableExport and the like.
	 */
	private function isSecureView(Wopi $wopi, File $file): bool {
		return $wopi->getHideDownload() || $this->hasWatermark($wopi, $file);
	}

	private function hasWatermark(Wopi $wopi, File $file): bool {
		return $this->permissionManager->shouldWatermarkByNode($file, $wopi->getEditorUid(), $this->getShareForWopiToken($wopi, $file));
	}

	/**
	 * Whether the request may read the contents of a file in secure view. The access
	 * token does not answer that, as the browser is handed the same one, so the request
	 * has to be proven to come from Collabora or at least held to not being a browser.
	 */
	private function mayReadSecureViewContents(): bool {
		if ($this->wopiMiddleware->isTrustedWopiServer() || !$this->requestIsFromABrowser()) {
			return true;
		}

		$this->logger->warning('Not serving the contents of a file in secure view as the request came from a browser. Generate a WOPI proof key on the Collabora server or configure the WOPI allow list to tell Collabora apart from a browser.');
		return false;
	}

	/**
	 * Browsers set the Sec-Fetch-* headers on every request and forbid scripts from
	 * removing them, while the Collabora server sends none of them.
	 */
	private function requestIsFromABrowser(): bool {
		foreach (['Sec-Fetch-Site', 'Sec-Fetch-Mode', 'Sec-Fetch-Dest'] as $header) {
			if ($this->request->getHeader($header) !== '') {
				return true;
			}
		}

		return false;
	}

	private function getShareForWopiToken(Wopi $wopi, File $file): ?IShare {
		try {
			$shareToken = $wopi->getShare();
			if ($shareToken) {
				return $this->shareManager->getShareByToken($shareToken);
			}
			return $this->helper->getShareFromNode($file);
		} catch (ShareNotFound) {
		}

		return null;
	}

	/**
	 * Endpoint to return the template file that is requested by collabora to create a new document
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: 'wopi/template/{fileId}')]
	public function getTemplate(string $fileId, string $access_token): JSONResponse|StreamResponse {
		try {
			$wopi = $this->getWopi($access_token);
		} catch (UnknownTokenException $e) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		} catch (ExpiredTokenException $e) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}

		if ((int)$fileId !== $wopi->getTemplateId()) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		try {
			$this->templateManager->setUserId($wopi->getOwnerUid());
			$file = $this->templateManager->get($wopi->getTemplateId());
			$response = new StreamResponse($file->fopen('rb'));
			$response->addHeader('Content-Disposition', 'attachment');
			$response->addHeader('Content-Type', 'application/octet-stream');
			return $response;
		} catch (\Exception $e) {
			$this->logger->error('getTemplate failed: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Resolves the persistent links of the remote links a presentation names to the files and
	 * read only access tokens of the user who holds the token.
	 *
	 * The body carries PersistentLinks, the links asked about, and the answer carries one entry
	 * for each of them in Links. DEFAULTS, the question for files offered to every user from the
	 * start, gets no entry.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'POST', url: 'wopi/files/{fileId}/linkaccess')]
	public function linkAccess(
		string $fileId,
		#[\SensitiveParameter]
		string $access_token,
	): JSONResponse {
		try {
			$wopi = $this->wopiMapper->getWopiForToken($access_token);
			$file = $this->getFileForWopiToken($wopi);
			if (!($file instanceof File)) {
				throw new NotFoundException('No valid file found for ' . $fileId);
			}
		} catch (NotFoundException|UnknownTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		} catch (ExpiredTokenException $e) {
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		} catch (\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		$persistentLinks = $this->request->getParam('PersistentLinks');
		if (!is_array($persistentLinks)) {
			$persistentLink = $this->request->getParam('PersistentLink');
			$persistentLinks = is_string($persistentLink) ? [$persistentLink] : [];
		}
		if (count($persistentLinks) === 0) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}
		$persistentLinks = array_slice($persistentLinks, 0, RemoteLinkService::MAX_LINKS);

		// The entries carry read only tokens for other files of the user, so they go only to a
		// request that is proven to come from Collabora Online, through a WOPI proof or the
		// allow list. The access token alone proves nothing, because the browser holds it too.
		if (!$this->wopiMiddleware->isTrustedWopiServer()) {
			$this->logger->warning('Not resolving the remote links as the request could not be verified to originate from the Collabora server. Generate a WOPI proof key on the Collabora server or configure the WOPI allow list.');
			return new JSONResponse(['Links' => $this->remoteLinkService->denyLinks($persistentLinks)]);
		}

		if (!$this->canResolveRemoteLinks($wopi, $wopi->getVersion())) {
			return new JSONResponse(['Links' => $this->remoteLinkService->denyLinks($persistentLinks)]);
		}

		// The request came to the WOPISrc of the open document, so its base is the one the
		// entries must use for the linked files.
		$requestUrl = $this->urlGenerator->getAbsoluteURL($this->request->getRequestUri());
		$base = $this->wopiSrc->baseUrlFromWopiSrc($requestUrl) ?? $this->wopiSrc->baseUrl();

		return new JSONResponse([
			'Links' => $this->remoteLinkService->resolveLinks($wopi, $file, $persistentLinks, $base),
		]);
	}

	/**
	 * Whether the session can turn a persistent link into a file of its user: a logged in user
	 * of this instance who opened the document from their own files, in the current version
	 * of the document, not direct editing. A session on a share link reaches the document
	 * through the share, so it does not look up the links in the files of the user either.
	 */
	private function canResolveRemoteLinks(Wopi $wopi, string $version): bool {
		return $wopi->getTokenType() === Wopi::TOKEN_TYPE_USER
			&& !empty($wopi->getEditorUid())
			&& empty($wopi->getShare())
			&& $version === '0'
			&& !$wopi->isRemoteToken()
			&& !$wopi->getDirect();
	}

	/**
	 * Check if the encryption module uses a master key.
	 */
	private function isMasterKeyEnabled(): bool {
		try {
			$util = \OCP\Server::get(\OCA\Encryption\Util::class);
			return $util->isMasterKeyEnabled();
		} catch (QueryException) {
			// No encryption module enabled
			return false;
		}
	}

	private function getWopiUrlForFile(Wopi $wopi, File $file): string {
		return $this->wopiSrc->forFile($file->getId()) . '?access_token=' . $wopi->getToken();
	}

	private function getWopiUrlForTemplate(Wopi $wopi): string {
		return $this->wopiSrc->forTemplate($wopi->getTemplateId()) . '?access_token=' . $wopi->getToken();
	}

	private function generateSettingToken(string $userId): string {
		return $this->settingsService->generateIframeToken('user', $userId)['token'];
	}

	private function generateSettings(string $token, string $type, string $userId = ''): array {
		$nextcloudUrl = $this->appConfig->getNextcloudUrl() ?: trim($this->urlGenerator->getAbsoluteURL(''), '/');
		$uri = $nextcloudUrl . '/index.php/apps/richdocuments/wopi/settings' . '?type=' . $type . '&access_token=' . $token . '&fileId=' . '-1';
		$etag = $this->settingsService->getFolderEtag($type) . $this->settingsService->getPresentationFolderEtag($type, $userId);
		return [
			'uri' => $uri,
			'stamp' => $etag
		];
	}
}

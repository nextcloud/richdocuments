<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Richdocuments\Middleware;

use OCA\Richdocuments\AppInfo\Application;
use OCA\Richdocuments\Controller\Attribute\RestrictToWopiServer;
use OCA\Richdocuments\Controller\WopiController;
use OCA\Richdocuments\Db\Wopi;
use OCA\Richdocuments\Db\WopiMapper;
use OCA\Richdocuments\Exceptions\ExpiredTokenException;
use OCA\Richdocuments\Exceptions\UnknownTokenException;
use OCA\Richdocuments\Exceptions\WopiException;
use OCA\Richdocuments\Helper;
use OCA\Richdocuments\Service\DiscoveryService;
use OCA\Richdocuments\Service\ProofKeyService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\IpUtils;

class WOPIMiddleware extends Middleware {
	private ?Wopi $validatedWopi = null;

	/**
	 * The settings endpoints address a settings path instead of a file, so they are
	 * exempt from the file bound checks below. Any new settings endpoint has to be
	 * listed here.
	 */
	private const array SETTINGS_METHODS = ['getSettings', 'uploadSettingsFile', 'deleteSettingsFile'];

	public function __construct(
		private readonly IConfig $config,
		private readonly IURLGenerator $urlGenerator,
		private readonly IRequest $request,
		private readonly DiscoveryService $discoveryService,
		private readonly WopiMapper $wopiMapper,
		private readonly LoggerInterface $logger,
		private readonly ProofKeyService $proofKeyService,
		private bool $isWOPIRequest = false,
		private bool $isTrustedWopiServer = false,
	) {
	}

	#[\Override]
	public function beforeController($controller, $methodName): void {
		parent::beforeController($controller, $methodName);
		$this->validatedWopi = null;

		// Check controllers that are only supposed to be called by Collabora directly
		$reflectionClass = new ReflectionClass($controller);
		$hasClassAttribute = !empty($reflectionClass->getAttributes(RestrictToWopiServer::class));

		$reflectionMethod = new ReflectionMethod($controller, $methodName);
		$hasMethodAttribute = !empty($reflectionMethod->getAttributes(RestrictToWopiServer::class));

		$isRestricted = $hasClassAttribute || $hasMethodAttribute;
		if ($isRestricted && !$this->isWOPIAllowed()) {
			throw new NotPermittedException();
		}

		if (!$controller instanceof WopiController) {
			return;
		}

		if (in_array($methodName, self::SETTINGS_METHODS, true)) {
			return;
		}

		try {
			$accessToken = Helper::getWopiAccessToken($this->request);

			$wopiProof = $this->request->getHeader('X-WOPI-Proof');
			$wopiProofOld = $this->request->getHeader('X-WOPI-ProofOld');
			$hasProofKey = $this->discoveryService->hasProofKey();

			// This could mean the discovery cache needs to be updated
			//     e.g. if Collabora sends a WOPI proof but the cached discovery
			//          says there is not one, then we should re-fetch it
			if ($hasProofKey !== (bool)$wopiProof) {
				$this->discoveryService->fetch();
				$hasProofKey = $this->discoveryService->hasProofKey();
			}

			if ($hasProofKey) {
				$wopiTimestamp = $this->request->getHeader('X-WOPI-TimeStamp');
				$unixTimestamp = $this->proofKeyService->ticksToUnixTimestamp((int)$wopiTimestamp);
				$wopiTimestampIsOld = $this->proofKeyService->isOldTimestamp($unixTimestamp);

				if ($wopiTimestampIsOld) {
					throw new WopiException('X-WOPI-TimeStamp header is older than 20 minutes');
				}

				$url = $this->urlGenerator->getAbsoluteURL($this->request->getRequestUri());

				$isProofValid = $this->proofKeyService->isProofValid(
					$accessToken,
					$url,
					$wopiTimestamp,
					$wopiProof,
					$wopiProofOld
				);

				if (!$isProofValid) {
					throw new WopiException('Invalid WOPI proof');
				}

				$this->isTrustedWopiServer = true;
			} elseif ($this->isWopiServerAddress()) {
				$this->isTrustedWopiServer = true;
			}

			$fileId = $this->request->getParam('fileId');
			[$fileId, ,] = Helper::parseFileId($fileId);
			$wopi = $this->wopiMapper->getWopiForToken($accessToken);
			if ((int)$fileId !== $wopi->getFileid() && (int)$fileId !== $wopi->getTemplateId()) {
				throw new NotPermittedException();
			}
		} catch (UnknownTokenException|ExpiredTokenException $e) {
			if ($this->request->getMethod() === 'POST') {
				$this->logger->error('Failed to validate WOPI access during save', [ 'exception' => $e ]);
			} else {
				$this->logger->info('Invalid token for WOPI access', [ 'exception' => $e ]);
			}
			throw new NotPermittedException();
		} catch (WopiException $e) {
			$this->logger->error('WOPI error: ' . $e->getMessage(), [
				'exception' => $e,
			]);
			throw new WopiException();
		} catch (\Exception $e) {
			$this->logger->error('Failed to validate WOPI access', [ 'exception' => $e ]);
			throw new NotPermittedException();
		}

		$this->validatedWopi = $wopi;
		$this->isWOPIRequest = true;
	}

	/**
	 * The WOPI session of the current request, if the request passed all checks
	 * of this middleware with the given access token.
	 */
	public function getValidatedWopi(
		#[\SensitiveParameter]
		string $accessToken,
	): ?Wopi {
		return $this->validatedWopi?->getToken() === $accessToken ? $this->validatedWopi : null;
	}

	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		if ($exception instanceof WopiException && $controller instanceof WopiController) {
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		if ($exception instanceof NotPermittedException && $controller instanceof WopiController) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		if ($controller instanceof WopiController) {
			$this->logger->error('Uncaught error: ' . $exception->getMessage(), [ 'exception' => $exception ]);
			return new JSONResponse([
				'message' => 'Error'
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		throw $exception;
	}

	public function isWOPIAllowed(): bool {
		$allowedRanges = $this->config->getAppValue(Application::APPNAME, 'wopi_allowlist');
		if ($allowedRanges === '') {
			return true;
		}

		$userIp = $this->request->getRemoteAddress();
		if ($this->matchesAllowList($userIp, $allowedRanges)) {
			return true;
		}

		$this->logger->warning('WOPI request denied from ' . $userIp . ' as it does not match the configured ranges: ' . $allowedRanges);
		return false;
	}

	/**
	 * Whether the remote address is covered by the configured allow list.
	 *
	 * In contrast to isWOPIAllowed() an unconfigured allow list is not a match, as
	 * an empty allow list proves nothing about the origin of the request.
	 */
	public function isWopiServerAddress(): bool {
		$allowedRanges = $this->config->getAppValue(Application::APPNAME, 'wopi_allowlist');
		if ($allowedRanges === '') {
			return false;
		}

		return $this->matchesAllowList($this->request->getRemoteAddress(), $allowedRanges);
	}

	private function matchesAllowList(string $address, string $allowedRanges): bool {
		return IpUtils::checkIp($address, preg_split('/(\s|,|;|\|)+/', $allowedRanges));
	}

	public function isWOPIRequest(): bool {
		return $this->isWOPIRequest;
	}

	/**
	 * Whether the current request could be proven to originate from the Collabora
	 * server, either through a valid WOPI proof or through the configured allow list.
	 *
	 * Access tokens alone are no proof, as they are also handed out to the browser.
	 */
	public function isTrustedWopiServer(): bool {
		return $this->isTrustedWopiServer;
	}
}

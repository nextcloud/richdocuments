<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\Storage;

use OC\Files\Storage\Wrapper\Wrapper;
use OCA\Richdocuments\Middleware\WOPIMiddleware;
use OCA\Richdocuments\PermissionManager;
use OCA\Richdocuments\Service\SecureViewService;
use OCP\Files\ForbiddenException;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Server;
use Psr\Log\LoggerInterface;

class SecureViewWrapper extends Wrapper {
	private readonly PermissionManager $permissionManager;
	private readonly WOPIMiddleware $wopiMiddleware;
	private readonly IRootFolder $rootFolder;
	private readonly IUserSession $userSession;
	private readonly SecureViewService $secureViewService;
	private readonly IRequest $request;

	private readonly string $mountPoint;

	public function __construct(array $parameters) {
		parent::__construct($parameters);

		$this->permissionManager = Server::get(PermissionManager::class);
		$this->wopiMiddleware = Server::get(WOPIMiddleware::class);
		$this->rootFolder = Server::get(IRootFolder::class);
		$this->userSession = Server::get(IUserSession::class);
		$this->secureViewService = Server::get(SecureViewService::class);
		$this->request = Server::get(IRequest::class);

		$this->mountPoint = $parameters['mountPoint'];
	}

	#[\Override]
	public function fopen($path, $mode) {
		$this->checkFileAccess($path);

		return $this->storage->fopen($path, $mode);
	}

	#[\Override]
	public function file_get_contents(string $path): false|string {
		$this->checkFileAccess($path);

		return $this->storage->file_get_contents($path);
	}

	#[\Override]
	public function copy(string $source, string $target): bool {
		$this->checkSourceAndTarget($source, $target);

		return parent::copy($source, $target);
	}

	#[\Override]
	public function copyFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		$this->checkSourceAndTarget($sourceInternalPath, $targetInternalPath, $sourceStorage);

		return parent::copyFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}

	#[\Override]
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		$this->checkSourceAndTarget($sourceInternalPath, $targetInternalPath, $sourceStorage);

		return parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		$this->checkSourceAndTarget($source, $target);

		return parent::rename($source, $target);
	}

	#[\Override]
	public function getDirectDownload(string $path): array|false {
		$download = parent::getDirectDownload($path);
		return $download && $this->isDirectDownloadAllowed($path) ? $download : false;
	}

	#[\Override]
	public function getDirectDownloadById(string $fileId): array|false {
		$download = parent::getDirectDownloadById($fileId);
		if (!$download) {
			return false;
		}

		$path = $this->getCache()->getPathById((int)$fileId);
		return $path !== null && $this->isDirectDownloadAllowed($path) ? $download : false;
	}

	private function isDirectDownloadAllowed(string $path): bool {
		try {
			return !$this->secureViewService->shouldSecure($path, $this, false);
		} catch (NotFoundException) {
			return false;
		} catch (\Throwable $e) {
			Server::get(LoggerInterface::class)->warning('Could not check secure view for a direct download, denying it', ['exception' => $e]);
			return false;
		}
	}

	/**
	 * @throws ForbiddenException
	 */
	private function checkFileAccess(string $path): void {
		// Only block direct client-facing downloads (GET requests). Server-side operations
		// such as template creation and background jobs are non-GET or have no HTTP context
		// and must not be blocked even when secure view applies.
		if (!$this->wopiMiddleware->isWOPIRequest()
			&& $this->request->getMethod() === 'GET'
			&& $this->secureViewService->shouldSecure($path, $this, false)) {
			throw new ForbiddenException('Download blocked due the secure view policy', false);
		}
	}

	private function checkSourceAndTarget(string $source, string $target, ?IStorage $sourceStorage = null): void {
		if ($this->secureViewService->shouldSecure($source, $sourceStorage ?? $this, $sourceStorage instanceof IStorage)
			&& !$this->secureViewService->shouldSecure($target, $this)
		) {
			throw new ForbiddenException('Download blocked due the secure view policy. The source requires secure view that the target cannot offer.', false);
		}
	}
}

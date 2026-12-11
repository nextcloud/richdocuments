<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Richdocuments\DirectEditing;

use OCA\Richdocuments\AppInfo\Application;
use OCA\Richdocuments\Capabilities;
use OCA\Richdocuments\Service\CapabilitiesService;
use OCA\Richdocuments\Service\DirectEditingViewService;
use OCA\Richdocuments\Service\UserScopeService;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\Response;
use OCP\DirectEditing\IEditor;
use OCP\DirectEditing\IToken;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

class OfficeDirectEditor implements IEditor {

	public function __construct(
		private readonly CapabilitiesService $capabilitiesService,
		private readonly Capabilities $capabilities,
		private readonly CreateDocument $createDocument,
		private readonly CreateSpreadsheet $createSpreadsheet,
		private readonly CreatePresentation $createPresentation,
		private readonly CreateDrawing $createDrawing,
		private readonly DirectEditingViewService $viewService,
		private readonly UserScopeService $userScopeService,
		private readonly LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function getId(): string {
		return Application::APPNAME;
	}

	#[\Override]
	public function getName(): string {
		return $this->capabilitiesService->getProductName();
	}

	#[\Override]
	public function getMimetypes(): array {
		return $this->capabilities->getDefaultMimetypes();
	}

	#[\Override]
	public function getMimetypesOptional(): array {
		return $this->capabilities->getOptionalMimetypes();
	}

	#[\Override]
	public function getCreators(): array {
		return [
			$this->createDocument,
			$this->createSpreadsheet,
			$this->createPresentation,
			$this->createDrawing,
		];
	}

	#[\Override]
	public function isSecure(): bool {
		return true;
	}

	#[\Override]
	public function open(IToken $token): Response {
		$token->useTokenScope();
		$userId = $token->getUser();
		// useTokenScope() only sets OC_User; populate IUserSession + FS scope so
		// downstream services (TokenManager, FederationService) see the user.
		$this->userScopeService->setUserScope($userId);
		$this->userScopeService->setFilesystemScope($userId);

		try {
			$file = $token->getFile();
			return $this->viewService->render($file, $userId);
		} catch (NotFoundException $e) {
			$this->logger->error('Failed to open direct editing token: file not found', ['exception' => $e]);
			return new NotFoundResponse();
		} catch (\Throwable $e) {
			$this->logger->error('Failed to open direct editing token', ['exception' => $e]);
			return new NotFoundResponse();
		}
	}
}

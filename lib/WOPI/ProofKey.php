<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Richdocuments\WOPI;

readonly class ProofKey {
	public function __construct(
		private ?string $exponent,
		private ?string $modulus,
		private ?string $value,
	) {
	}

	public function getExponent(): ?string {
		return $this->exponent;
	}

	public function getModulus(): ?string {
		return $this->modulus;
	}

	public function getValue(): ?string {
		return $this->value;
	}
}

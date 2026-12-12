<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCA\Forms\Vendor\Symfony\Component\Uid\Uuid;

/**
 * Immutable correlation ID of a form element: a UUID v7 that the element keeps in copies of its form and in exports
 */
trait CorrelationIdTrait {
	protected ?string $correlationId = null;

	public function getCorrelationId(): ?string {
		return $this->correlationId;
	}

	/**
	 * @throws \LogicException if the element already has a correlation ID
	 */
	public function setCorrelationId(?string $correlationId): void {
		if ($this->correlationId !== null) {
			throw new \LogicException('The correlation ID of a form element is immutable');
		}
		$this->correlationId = $correlationId;
		$this->markFieldUpdated('correlationId');
	}

	/**
	 * Assigns a new UUID v7 if the element has no correlation ID yet
	 */
	public function assignCorrelationId(): void {
		if ($this->correlationId === null) {
			$this->setCorrelationId(Uuid::v7()->toRfc4122());
		}
	}
}

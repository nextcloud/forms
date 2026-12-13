<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit;

/**
 * Readable correlation IDs for test fixtures, matching tests/fixtures/jump-paths.json
 */
trait CorrelationIdsTrait {
	/**
	 * The correlation ID of the question with id `$id`
	 */
	private static function q(int $id): string {
		return sprintf('00000000-0000-7000-8000-%012d', $id);
	}

	/**
	 * The correlation ID of the option with id `$id`
	 */
	private static function o(int $id): string {
		return sprintf('00000000-0000-7000-8001-%012d', $id);
	}
}

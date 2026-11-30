<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Exception;

/**
 * The result webhook of a submission is still being called by an earlier request
 */
class ResultPendingException extends \Exception {
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Exception;

/**
 * A result webhook call did not yield a usable result message.
 * The message is translated and safe to show to form editors.
 */
class ResultWebhookException extends \Exception {
}

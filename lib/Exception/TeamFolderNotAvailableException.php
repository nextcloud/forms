<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Exception;

use OCP\Files\NotFoundException;

/**
 * The folder of a team cannot be reached at the moment, other than one that a team does not have
 */
class TeamFolderNotAvailableException extends NotFoundException {
}

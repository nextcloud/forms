/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

interface LockableForm {
	lockedBy?: string | null
	lockedUntil?: number | null
}

/**
 * Whether the form is locked until its files have been moved to or from a team, which no user can unlock
 *
 * @param form the form
 */
export function isMovingFiles(form: LockableForm): boolean {
	return form.lockedUntil === 0 && !form.lockedBy
}

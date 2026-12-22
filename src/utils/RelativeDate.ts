/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import moment from '@nextcloud/moment'

/**
 * A date relative to now, like "3 days ago", in the language of the user interface
 *
 * @param date The date, or a Unix timestamp in seconds.
 * @return The relative date.
 */
export function relativeDate(date: Date | number): string {
	return moment(typeof date === 'number' ? date * 1000 : date)
		.locale(window.OC?.getLanguage())
		.fromNow()
}

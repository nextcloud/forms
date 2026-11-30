/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Get the text content of an HTML string, e.g. for screen-reader announcements.
 * DOMParser neither runs scripts nor loads resources of the parsed document.
 *
 * @param html The HTML to convert
 */
export default function htmlToText(html: string): string {
	if (!html) {
		return ''
	}
	const doc = new DOMParser().parseFromString(html, 'text/html')
	return (doc.body.textContent ?? '').replace(/\s+/g, ' ').trim()
}

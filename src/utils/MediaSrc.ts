/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { generateUrl, getRootUrl } from '@nextcloud/router'

/**
 * Get the token of a public share link of this instance, or of its download address; the
 * server only accepts such links on trusted domains
 *
 * @param address the address entered for the item
 * @return the share token, or null for any other address
 */
export function getShareToken(address: string): string | null {
	let parsed: URL
	try {
		parsed = new URL(address)
	} catch {
		return null
	}
	if (!parsed.pathname.startsWith(getRootUrl() + '/')) {
		return null
	}
	return (
		parsed.pathname
			.slice(getRootUrl().length)
			.match(
				/^(?:\/index\.php)?\/s\/([A-Za-z0-9-]+)(?:\/download(?:\/[^/]+)?)?\/?$/,
			)?.[1] ?? null
	)
}

/**
 * Get the address that serves the file itself for the link of a public share: the share's
 * preview on this instance for an image, its download address otherwise
 *
 * @param address the address entered for the item
 * @param type the type of the media
 * @param previewSize the largest width and height of the preview of an image
 * @return the address of the file for a public share link, otherwise the address itself
 */
export function toMediaSrc(
	address: string,
	type: string | null,
	previewSize = { x: 1280, y: 800 },
): string {
	const token = getShareToken(address)
	if (!token) {
		return address
	}
	return type === 'image'
		? generateUrl('/apps/files_sharing/publicpreview/{token}', { token })
				+ `?x=${previewSize.x}&y=${previewSize.y}&a=1`
		: generateUrl('/s/{token}/download', { token })
}

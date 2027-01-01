/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsHeaderImage } from '../types/Entities.d.ts'

import { loadState } from '@nextcloud/initial-state'
import { generateUrl, getRootUrl } from '@nextcloud/router'
import { reactive } from 'vue'

const headerImageVersions = reactive<Record<string, string>>(
	loadState('forms', 'headerImageVersions', {}),
)

const HEADER_IMAGE_PREVIEW_WIDTH = 800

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

/**
 * Get the address that serves a header image: the library image of its file name, or its smaller copy for a preview
 * that small, or the image of its share link
 *
 * @param headerImage the header image of a form
 * @param previewSize the largest width and height of the preview
 * @return the address of the image, or an empty string for none
 */
export function toHeaderImageSrc(
	headerImage: FormsHeaderImage | null | undefined,
	previewSize = { x: 1600, y: 1600 },
): string {
	if (headerImage?.library) {
		return previewSize.x <= HEADER_IMAGE_PREVIEW_WIDTH
			? toHeaderImagePreviewSrc(headerImage.library)
			: withHeaderImageVersion(
					generateUrl(
						'/apps/forms/header-images/{name}',
						{ name: headerImage.library },
						{ noRewrite: true },
					),
					headerImage.library,
				)
	}
	return headerImage?.url ? toMediaSrc(headerImage.url, 'image', previewSize) : ''
}

/**
 * Get the address that serves the smaller copy of a library image that the picker shows
 *
 * @param name the file name of the library image
 * @return the address of the copy
 */
export function toHeaderImagePreviewSrc(name: string): string {
	return withHeaderImageVersion(
		generateUrl(
			'/apps/forms/header-images/{name}/preview',
			{ name },
			{ noRewrite: true },
		),
		name,
	)
}

/**
 * @param name the file name of a library image
 * @return whether the image is shipped with the app, not uploaded by an admin
 */
export function isShippedHeaderImage(name: string): boolean {
	return !(name in headerImageVersions)
}

/**
 * Give a library image a new version, so that its addresses show its replaced file
 *
 * @param name the file name of the library image
 */
export function renewHeaderImageVersion(name: string): void {
	setHeaderImageVersion(name, Date.now().toString(36))
}

/**
 * Set the version of a library image, for pages that do not provide the versions as initial state
 *
 * @param name the file name of the library image
 * @param version the version of its file
 */
export function setHeaderImageVersion(name: string, version: string): void {
	headerImageVersions[name] = version
}

/**
 * @param src the address of a library image or of its smaller copy
 * @param name the file name of the library image
 * @return the address with the version of the image, if it has one
 */
function withHeaderImageVersion(src: string, name: string): string {
	const version = headerImageVersions[name]
	return version ? `${src}?v=${encodeURIComponent(version)}` : src
}

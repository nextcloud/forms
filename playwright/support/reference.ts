/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

type Reference = { richObjectType: string; richObject: Record<string, unknown> }

/**
 * Get the preview data of a link as the user of the page
 *
 * @param page the current page
 * @param link the link to a form
 * @param isGuest whether to use the endpoint for pages without account
 * @return the preview data, null if the link has no preview for the user
 */
export async function resolveReference(
	page: Page,
	link: string,
	isGuest = false,
): Promise<Reference | null> {
	const response = await page.request.get(
		`../ocs/v2.php/references/${isGuest ? 'resolvePublic' : 'resolve'}?reference=${encodeURIComponent(link)}${isGuest ? '&sharingToken=none' : ''}`,
		{ headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } },
	)
	return (await response.json()).ocs.data.references[link]
}

/**
 * Show the preview of a link with the script that other apps load for it
 *
 * @param page the current page, on any page of the instance
 * @param reference the preview data
 * @return the preview
 */
export async function showReference(
	page: Page,
	reference: Reference,
): Promise<Locator> {
	await page.evaluate(async ({ richObjectType, richObject }) => {
		const webroot = document.head.querySelector<HTMLScriptElement>(
			'script[src*="/apps/forms/js/"], script[src*="/apps-writable/forms/js/"]',
		)!.src
		await import(webroot.replace(/\/js\/.*$/, '/js/forms-reference.mjs'))
		const el = document.createElement('div')
		el.id = 'reference'
		document.body.replaceChildren(el)
		await window._vue_richtext_widgets[richObjectType].callback(el, {
			richObjectType,
			richObject,
			accessible: true,
		})
	}, reference)
	return page.locator('#reference')
}

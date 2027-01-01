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
 * Load the script that other apps load for links to forms into the page
 *
 * @param page the current page, on any page of Forms
 */
export async function loadScript(page: Page): Promise<void> {
	await page.evaluate(async () => {
		const script = document.querySelector<HTMLScriptElement>(
			'script[src*="/forms/js/"]',
		)!
		await import(script.src.replace(/\/js\/.*$/, '/js/forms-reference.mjs'))
		const el = document.createElement('div')
		el.id = 'reference'
		document.body.replaceChildren(el)
	})
}

/**
 * Show the preview of a link
 *
 * @param page the current page, on any page of Forms
 * @param reference the preview data
 * @return the preview
 */
export async function showReference(
	page: Page,
	reference: Reference,
): Promise<Locator> {
	await loadScript(page)
	await page.evaluate(async ({ richObjectType, richObject }) => {
		await window._vue_richtext_widgets[richObjectType].callback(
			document.getElementById('reference')!,
			{ richObjectType, richObject, accessible: true },
		)
	}, reference)
	return page.locator('#reference')
}

/**
 * Show the element of the Smart Picker for forms
 *
 * @param page the current page
 * @param allowPublicLink whether the administration allows public links
 * @return the picker
 */
export async function showPicker(
	page: Page,
	allowPublicLink = true,
): Promise<Locator> {
	await page.goto('apps/forms')
	await page.evaluate((pickerAllowPublicLink) => {
		for (const [key, value] of Object.entries({
			pickerAllowPublicLink,
			pickerAllowPermitAll: true,
		})) {
			const state = document.createElement('input')
			state.type = 'hidden'
			state.id = `initial-state-forms-${key}`
			state.value = btoa(JSON.stringify(value))
			document.documentElement.append(state)
		}
	}, allowPublicLink)
	await loadScript(page)
	await page.evaluate(async () => {
		const result =
			await window._vue_richtext_custom_picker_elements.forms.callback(
				document.getElementById('reference')!,
				{ providerId: 'forms', accessible: false },
			)
		result.element.addEventListener('submit', (event: CustomEvent) => {
			window.insertedLink = event.detail
		})
	})
	return page.locator('#reference')
}

/**
 * Get the link the Smart Picker inserted last and forget it
 *
 * @param page the page with the picker
 */
export async function getInsertedLink(page: Page): Promise<string> {
	const link = await page.waitForFunction(() => window.insertedLink)
	await page.evaluate(() => delete window.insertedLink)
	return (await link.jsonValue()) as string
}

/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest)

/**
 * Create a form with a named short and choice question and one submission
 *
 * @param request the API request context of the logged-in user
 */
async function createForm(request: APIRequestContext) {
	const created = await api(request, 'POST', '/forms')
	await api(request, 'PATCH', `/forms/${created.id}`, {
		keyValuePairs: { title: 'Technical keys' },
	})
	const email = await api(request, 'POST', `/forms/${created.id}/questions`, {
		type: 'short',
		text: 'Email',
	})
	await api(request, 'PATCH', `/forms/${created.id}/questions/${email.id}`, {
		keyValuePairs: { name: 'email' },
	})
	const colour = await api(request, 'POST', `/forms/${created.id}/questions`, {
		type: 'multiple_unique',
		text: 'Colour',
	})
	await api(request, 'PATCH', `/forms/${created.id}/questions/${colour.id}`, {
		keyValuePairs: { name: 'colour' },
	})
	const options = await api(
		request,
		'POST',
		`/forms/${created.id}/questions/${colour.id}/options`,
		{ optionTexts: ['Red', 'Blue'] },
	)
	await api(
		request,
		'PATCH',
		`/forms/${created.id}/questions/${colour.id}/options/${options[0].id}`,
		{ keyValuePairs: { name: 'red' } },
	)
	await api(request, 'POST', `/forms/${created.id}/submissions`, {
		answers: {
			[email.id]: ['jane@example.com'],
			[colour.id]: [String(options[0].id)],
		},
	})
	return created
}

/**
 * Download the responses as CSV from the open options menu
 *
 * @param page the page showing the results with the options menu open
 */
async function downloadCsv(page: Page): Promise<string[]> {
	await page.getByRole('menuitem', { name: 'Download' }).click()
	const downloading = page.waitForEvent('download')
	await page.getByRole('menuitem', { name: 'CSV' }).click()
	const download = await downloading
	return (await (await download.createReadStream()).toArray()).join('').split('\n')
}

test('Downloads the responses with technical keys', async ({ page }) => {
	await page.goto('apps/forms')
	const created = await createForm(page.request)

	await page.goto(`apps/forms/${created.hash}/results`)
	await page.getByRole('button', { name: 'Options' }).click()
	await page
		.getByRole('menuitemcheckbox', { name: 'Technical keys as column headers' })
		.click()
	const lines = await downloadCsv(page)

	expect(lines[0]).toContain('"email","colour"')
	expect(lines[2]).toContain('"jane@example.com","[""red""]"')
})

test('Keeps the linked spreadsheet setting apart from downloads', async ({
	page,
}) => {
	await page.goto('apps/forms')
	const created = await createForm(page.request)
	await api(page.request, 'PATCH', `/forms/${created.id}`, {
		keyValuePairs: { path: '/', fileFormat: 'csv', fileTechnicalKeys: true },
	})

	await page.goto(`apps/forms/${created.hash}/results`)
	await page.getByRole('button', { name: 'Options' }).click()
	await expect(
		page.getByRole('menuitemcheckbox', {
			name: 'Technical keys in spreadsheet',
		}),
	).toBeChecked()
	await expect(
		page.getByRole('menuitemcheckbox', {
			name: 'Technical keys as column headers',
		}),
	).not.toBeChecked()
	const lines = await downloadCsv(page)

	expect(lines[0]).toContain('"Email","Colour"')
	expect(
		(await api(page.request, 'GET', `/forms/${created.id}`)).fileTechnicalKeys,
	).toBe(true)

	await page.getByRole('button', { name: 'Options' }).click()
	const saved = page.waitForResponse(
		(response) => response.request().method() === 'PATCH',
	)
	await page
		.getByRole('menuitemcheckbox', { name: 'Technical keys in spreadsheet' })
		.click()
	await saved
	expect(
		(await api(page.request, 'GET', `/forms/${created.id}`)).fileTechnicalKeys,
	).toBe(false)
})

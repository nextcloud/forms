/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest)

test('Downloads the responses with technical keys', async ({ page }) => {
	await page.goto('apps/forms')
	const created = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${created.id}`, {
		keyValuePairs: { title: 'Technical keys' },
	})
	const email = await api(page.request, 'POST', `/forms/${created.id}/questions`, {
		type: 'short',
		text: 'Email',
	})
	await api(page.request, 'PATCH', `/forms/${created.id}/questions/${email.id}`, {
		keyValuePairs: { name: 'email' },
	})
	const colour = await api(page.request, 'POST', `/forms/${created.id}/questions`, {
		type: 'multiple_unique',
		text: 'Colour',
	})
	await api(page.request, 'PATCH', `/forms/${created.id}/questions/${colour.id}`, {
		keyValuePairs: { name: 'colour' },
	})
	const options = await api(
		page.request,
		'POST',
		`/forms/${created.id}/questions/${colour.id}/options`,
		{ optionTexts: ['Red', 'Blue'] },
	)
	await api(
		page.request,
		'PATCH',
		`/forms/${created.id}/questions/${colour.id}/options/${options[0].id}`,
		{ keyValuePairs: { name: 'red' } },
	)
	await api(page.request, 'POST', `/forms/${created.id}/submissions`, {
		answers: {
			[email.id]: ['jane@example.com'],
			[colour.id]: [String(options[0].id)],
		},
	})

	await page.goto(`apps/forms/${created.hash}/results`)
	await page.getByRole('button', { name: 'Options' }).click()
	await page
		.getByRole('menuitemcheckbox', { name: 'Technical keys as column headers' })
		.click()
	await page.getByRole('menuitem', { name: 'Download' }).click()
	const downloading = page.waitForEvent('download')
	await page.getByRole('menuitem', { name: 'CSV' }).click()
	const download = await downloading
	const lines = (await (await download.createReadStream()).toArray())
		.join('')
		.split('\n')

	expect(lines[0]).toContain('"email","colour"')
	expect(lines[2]).toContain('"jane@example.com","red"')
})

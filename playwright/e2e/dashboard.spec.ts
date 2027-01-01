/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest)

/**
 * Open the results of a form and its options.
 *
 * @param page The page.
 * @param hash The hash of the form.
 */
async function openResultsOptions(page: Page, hash: string): Promise<void> {
	await page.goto(`apps/forms/${hash}/results/responses`)
	await page.getByRole('button', { name: 'Options' }).click()
}

test('The dashboard shows the responses to a chosen form while the user may see them', async ({
	page,
	browser,
	baseURL,
}) => {
	const recipient = await createRandomUser()
	const { id, hash } = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${id}`, {
		keyValuePairs: { title: 'Party survey' },
	})
	await api(page.request, 'POST', `/forms/${id}/submissions`, { answers: {} })
	const share = await api(page.request, 'POST', `/forms/${id}/shares`, {
		shareType: 0,
		shareWith: recipient.userId,
		permissions: ['submit', 'results'],
	})

	const recipientPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(recipientPage.request, recipient)
	const customize = recipientPage.getByRole('button', { name: 'Customize' })
	const widget = recipientPage.getByRole('checkbox', {
		name: 'Party survey: responses',
	})

	await recipientPage.goto('apps/dashboard')
	await customize.click()
	await expect(
		recipientPage.getByRole('checkbox', { name: 'Recent responses' }),
	).toBeAttached()
	await expect(widget).toHaveCount(0)

	await openResultsOptions(recipientPage, hash)
	const option = recipientPage.getByRole('menuitemcheckbox', {
		name: 'Show responses on dashboard',
	})
	await expect(option).not.toBeChecked()
	await option.click()
	await expect(
		recipientPage
			.getByText('The dashboard widget now shows the responses')
			.last(),
	).toBeVisible()
	await openResultsOptions(recipientPage, hash)
	await expect(option).toBeChecked()

	await recipientPage.goto('apps/dashboard')
	await customize.click()
	await expect(widget).toBeAttached()

	await api(page.request, 'PATCH', `/forms/${id}/shares/${share.id}`, {
		keyValuePairs: { permissions: ['submit'] },
	})
	await recipientPage.goto('apps/dashboard')
	await customize.click()
	await expect(
		recipientPage.getByRole('checkbox', { name: 'Recent responses' }),
	).toBeAttached()
	await expect(widget).toHaveCount(0)
	await recipientPage.close()
})

test('The dashboard option shows what is stored if the last change fails', async ({
	page,
}) => {
	const { id, hash } = await api(page.request, 'POST', '/forms')
	await api(page.request, 'POST', `/forms/${id}/submissions`, { answers: {} })
	let switchBack = () => {}
	const switchedBack = new Promise<void>((resolve) => (switchBack = resolve))
	await page.route(/config\/users\/forms\/dashboard_form/, async (route) => {
		await switchedBack
		if (route.request().postDataJSON().configValue === '0') {
			await route.fulfill({ status: 500 })
			return
		}
		await route.continue()
	})

	await openResultsOptions(page, hash)
	const option = page.getByRole('menuitemcheckbox', {
		name: 'Show responses on dashboard',
	})
	await option.click()
	await expect(option).toBeChecked()
	await option.click()
	await expect(option).not.toBeChecked()
	switchBack()
	await expect(
		page.getByText('Could not change the dashboard widget').last(),
	).toBeVisible()
	await expect(option).toBeChecked()
})

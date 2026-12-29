/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect, mergeTests } from '@playwright/test'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, appNavigationTest)

test.beforeEach(async ({ page }) => {
	for (const title of ['Ants', 'Bees']) {
		const { id } = await api(page.request, 'POST', '/forms')
		await api(page.request, 'PATCH', `/forms/${id}`, {
			keyValuePairs: { title },
		})
	}
	await page.goto('apps/forms')
})

test('Sharing a form that is not open opens its sharing options', async ({
	page,
	appNavigation,
}) => {
	await appNavigation.clickFormAction('Ants', 'Share form')

	await expect(page).toHaveURL(/\/edit$/)
	await expect(
		page.getByRole('complementary').getByText('Share link'),
	).toBeVisible()
})

test('Sharing a form closes the navigation on a narrow screen', async ({
	page,
	appNavigation,
}) => {
	await page.setViewportSize({ width: 600, height: 844 })
	await page.getByRole('button', { name: 'Open navigation' }).click()
	await appNavigation.clickFormAction('Ants', 'Share form')

	await expect(
		page.getByRole('complementary').getByText('Share link'),
	).toBeVisible()
	await expect(page.getByRole('button', { name: 'Open navigation' })).toBeVisible()
})

test('Archiving and unarchiving a form moves the focus to the next one', async ({
	page,
	appNavigation,
}) => {
	await appNavigation.clickFormAction('Bees', 'Archive form')
	await expect(appNavigation.getOwnForm('Bees')).toBeHidden()
	await expect(appNavigation.getOwnForm('Ants')).toBeFocused()

	await appNavigation.clickFormAction('Ants', 'Archive form')
	await expect(appNavigation.filterLocator).toBeFocused()

	await appNavigation.openArchivedForms()
	const archived = page
		.getByRole('list', { name: 'Archived forms' })
		.getByRole('listitem')
	await expect(archived).toHaveCount(2)
	const link = await archived.nth(1).getByRole('link').getAttribute('href')
	await archived.first().getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Unarchive form' }).click()
	await expect(archived).toHaveCount(1)
	await expect(archived.getByRole('link')).toBeFocused()
	await expect(archived.getByRole('link')).toHaveAttribute('href', link!)

	await archived.getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Unarchive form' }).click()
	await expect(archived).toHaveCount(0)
	await expect(
		page.getByRole('heading', { name: 'Archived forms', level: 2 }),
	).toBeFocused()
})

test('Only the owner is offered to unarchive or delete an archived form', async ({
	page,
	browser,
	baseURL,
}) => {
	const recipient = await createRandomUser()
	const { id } = await api(page.request, 'POST', '/forms')
	await api(page.request, 'POST', `/forms/${id}/shares`, {
		shareType: 0,
		shareWith: recipient.userId,
		permissions: ['submit', 'edit', 'results'],
	})
	await api(page.request, 'PATCH', `/forms/${id}`, {
		keyValuePairs: { state: 2 },
	})

	const recipientPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(recipientPage.request, recipient)
	await recipientPage.goto('apps/forms/archived')
	await recipientPage
		.getByRole('list', { name: 'Archived forms' })
		.getByRole('button', { name: 'Form actions' })
		.click()
	await expect(
		recipientPage.getByRole('menuitem', { name: 'Copy form' }),
	).toBeVisible()
	for (const name of ['Unarchive form', 'Move to trash', 'Delete form']) {
		await expect(recipientPage.getByRole('menuitem', { name })).toHaveCount(0)
	}
	await recipientPage.close()
})

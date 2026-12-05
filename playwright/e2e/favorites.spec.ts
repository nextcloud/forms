/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect, mergeTests } from '@playwright/test'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'
import { AppNavigationSection } from '../support/sections/AppNavigationSection.ts'

const test = mergeTests(randomUserTest, appNavigationTest)

test('A favorite form is listed under Favorites until it is removed', async ({
	page,
	appNavigation,
}) => {
	for (const title of ['Team offsite', 'Budget review']) {
		const form = await api(page.request, 'POST', '/forms')
		await api(page.request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: { title },
		})
	}
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await expect(appNavigation.favoriteFormsLocator).toHaveCount(0)

	await appNavigation.clickFormAction('Budget review', 'Add to favorites')

	await expect(appNavigation.getFavoriteForm('Budget review')).toBeVisible()
	await expect(appNavigation.getOwnForm('Budget review')).toBeHidden()
	await expect(
		appNavigation.favoriteFormsLocator.getByLabel('Shared with you'),
	).toHaveCount(0)
	await expect(appNavigation.ownFormsLocator).toHaveCount(1)

	await page.reload({ waitUntil: 'networkidle' })
	await expect(appNavigation.getFavoriteForm('Budget review')).toBeVisible()

	await appNavigation.filterLocator.fill('offsite')
	await expect(appNavigation.favoriteFormsLocator).toHaveCount(0)
	await appNavigation.filterLocator.fill('')

	await appNavigation.clickFormAction('Budget review', 'Remove from favorites')

	await expect(appNavigation.favoriteFormsLocator).toHaveCount(0)
	await expect(appNavigation.getOwnForm('Budget review')).toBeVisible()
})

test('A collapsed section stays collapsed and opens for the filter', async ({
	page,
	appNavigation,
}) => {
	const ownFormsList = appNavigation.navigationLocator.getByRole('list', {
		name: 'Your forms',
	})
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await expect(appNavigation.newFormLocator).toBeVisible()
	await expect(ownFormsList).toBeHidden()

	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Team offsite' },
	})
	await page.reload({ waitUntil: 'networkidle' })
	await expect(appNavigation.getOwnForm('Team offsite')).toBeVisible()

	await appNavigation.toggleSection('Your forms')
	await expect(appNavigation.getOwnForm('Team offsite')).toBeHidden()
	await expect(appNavigation.newFormLocator).toBeVisible()

	await page.reload({ waitUntil: 'networkidle' })
	await expect(appNavigation.getOwnForm('Team offsite')).toBeHidden()

	await appNavigation.filterLocator.fill('offsite')
	await expect(appNavigation.getOwnForm('Team offsite')).toBeVisible()
	await expect(
		appNavigation.navigationLocator.getByRole('button', {
			name: 'Your forms',
			exact: true,
		}),
	).toBeHidden()
	await appNavigation.filterLocator.fill('')
	await expect(appNavigation.getOwnForm('Team offsite')).toBeHidden()

	await appNavigation.toggleSection('Your forms')
	await expect(appNavigation.getOwnForm('Team offsite')).toBeVisible()
})

test('A shared favorite is removed when the share is deleted', async ({
	page,
	browser,
	baseURL,
}) => {
	const recipient = await createRandomUser()
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Shared survey' },
	})
	const shareData = { shareType: 0, shareWith: recipient.userId }
	const share = await api(
		page.request,
		'POST',
		`/forms/${form.id}/shares`,
		shareData,
	)

	const recipientPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(recipientPage.request, recipient)
	const recipientNavigation = new AppNavigationSection(recipientPage)
	await recipientPage.goto('apps/forms', { waitUntil: 'networkidle' })
	await recipientNavigation.clickFormAction('Shared survey', 'Add to favorites')
	await expect(recipientNavigation.getFavoriteForm('Shared survey')).toBeVisible()
	await recipientPage.mouse.move(900, 400)
	await expect(
		recipientNavigation.favoriteFormsLocator.getByLabel('Shared with you'),
	).toBeVisible()

	await api(page.request, 'DELETE', `/forms/${form.id}/shares/${share.id}`)
	await recipientPage.reload({ waitUntil: 'networkidle' })
	await expect(recipientNavigation.favoriteFormsLocator).toHaveCount(0)

	await api(page.request, 'POST', `/forms/${form.id}/shares`, shareData)
	const shared = await api(recipientPage.request, 'GET', '/forms?type=shared')
	expect(shared).toMatchObject([{ id: form.id, favorite: false }])
	await recipientPage.close()
})

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { runOcc } from '@nextcloud/e2e-test-server/docker'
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
	await expect(
		appNavigation.getFavoriteForm('Budget review'),
	).toHaveAccessibleName('Budget review Favorite')
	await expect(appNavigation.getOwnForm('Budget review')).toBeHidden()
	await expect(
		appNavigation.favoriteFormsLocator.getByText('Shared with you', {
			exact: true,
		}),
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

test('A collapsed section keeps showing the open form', async ({
	page,
	appNavigation,
}) => {
	const forms = []
	for (const title of ['Team offsite', 'Budget review']) {
		const form = await api(page.request, 'POST', '/forms')
		await api(page.request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: { title },
		})
		forms.push(form)
	}
	await page.goto(`apps/forms/${forms[0].hash}/submit`, {
		waitUntil: 'networkidle',
	})
	await appNavigation.toggleSection('Your forms')

	await expect(appNavigation.getOwnForm('Team offsite')).toBeVisible()
	await expect(appNavigation.getOwnForm('Budget review')).toBeHidden()
	await expect(
		appNavigation.navigationLocator.getByRole('button', {
			name: 'Your forms',
			exact: true,
		}),
	).toHaveAttribute('aria-expanded', 'false')

	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await expect(appNavigation.getOwnForm('Team offsite')).toBeHidden()
})

test('A form added to a collapsed section hands the focus to its toggle', async ({
	page,
	appNavigation,
}) => {
	for (const title of ['Team offsite', 'Budget review']) {
		const form = await api(page.request, 'POST', '/forms')
		await api(page.request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: { title },
		})
		if (title === 'Team offsite') {
			await api(page.request, 'POST', `/forms/${form.id}/favorite`)
		}
	}
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await appNavigation.toggleSection('Favorites')

	await appNavigation.clickFormAction('Budget review', 'Add to favorites')
	await expect(
		appNavigation.navigationLocator.getByRole('button', {
			name: 'Favorites',
			exact: true,
		}),
	).toBeFocused()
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
	await expect(recipientNavigation.getFavoriteForm('Shared survey')).toBeFocused()
	await recipientNavigation.getFavoriteForm('Shared survey').blur()
	await recipientPage.mouse.move(900, 400)
	await expect(
		recipientNavigation.favoriteFormsLocator.getByText('Shared with you', {
			exact: true,
		}),
	).toBeVisible()

	await api(page.request, 'DELETE', `/forms/${form.id}/shares/${share.id}`)
	await runOcc([
		'background-job:worker',
		'--interval=0',
		'OCA\\Forms\\BackgroundJob\\CleanUpFormAccessJob',
	])
	await recipientPage.reload({ waitUntil: 'networkidle' })
	await expect(recipientNavigation.favoriteFormsLocator).toHaveCount(0)

	await api(page.request, 'POST', `/forms/${form.id}/shares`, shareData)
	const shared = await api(recipientPage.request, 'GET', '/forms?type=shared')
	expect(shared).toMatchObject([{ id: form.id, favorite: false }])
	await recipientPage.close()
})

test('Favorites lists own and shared forms by their last change', async ({
	page,
	browser,
	baseURL,
	appNavigation,
}) => {
	const own = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${own.id}`, {
		keyValuePairs: { title: 'Team offsite' },
	})
	await api(page.request, 'POST', `/forms/${own.id}/favorite`)
	const ownChanged = (await api(page.request, 'GET', `/forms/${own.id}`))
		.lastUpdated

	const owner = await createRandomUser()
	const ownerPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(ownerPage.request, owner)
	const shared = await api(ownerPage.request, 'POST', '/forms')
	await api(ownerPage.request, 'PATCH', `/forms/${shared.id}`, {
		keyValuePairs: { title: 'Shared survey' },
	})
	const me = await (
		await page.request.get('../ocs/v2.php/cloud/user?format=json', {
			headers: { 'OCS-APIRequest': 'true' },
		})
	).json()
	await api(ownerPage.request, 'POST', `/forms/${shared.id}/shares`, {
		shareType: 0,
		shareWith: me.ocs.data.id,
	})
	await expect
		.poll(async () => {
			await api(ownerPage.request, 'PATCH', `/forms/${shared.id}`, {
				keyValuePairs: { title: 'Shared survey' },
			})
			return (await api(ownerPage.request, 'GET', `/forms/${shared.id}`))
				.lastUpdated
		})
		.toBeGreaterThan(ownChanged)
	await api(page.request, 'POST', `/forms/${shared.id}/favorite`)

	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await expect(appNavigation.favoriteFormsLocator).toHaveText([
		/Shared survey/,
		/Team offsite/,
	])
	await ownerPage.close()
})

test('An archived favorite can be removed from favorites', async ({
	page,
	appNavigation,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Old survey' },
	})
	await api(page.request, 'POST', `/forms/${form.id}/favorite`)
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { state: 2 },
	})
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await appNavigation.openArchivedForms()

	const dialog = page.getByRole('dialog', { name: 'Archived forms' })
	const item = dialog
		.getByRole('listitem')
		.filter({ has: page.getByRole('link', { name: 'Old survey' }) })
	await item.hover()
	await item.getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Remove from favorites' }).click()

	await expect
		.poll(async () => (await api(page.request, 'GET', '/forms'))[0].favorite)
		.toBe(false)
})

test('Only the owner can favorite a form permitted to all users but not shown to them', async ({
	page,
	browser,
	baseURL,
}) => {
	const recipient = await createRandomUser()
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: {
			title: 'Link survey',
			access: { permitAllUsers: true, showToAllUsers: false },
		},
	})

	const recipientPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(recipientPage.request, recipient)
	const recipientNavigation = new AppNavigationSection(recipientPage)
	await recipientPage.goto(`apps/forms/${form.hash}`, {
		waitUntil: 'networkidle',
	})
	const item = recipientNavigation.navigationLocator
		.getByRole('listitem')
		.filter({ has: recipientPage.getByRole('link', { name: 'Link survey' }) })
	await expect(item).toBeVisible()
	await item.hover()
	await expect(item.getByRole('button', { name: 'Form actions' })).toHaveCount(0)
	const response = await recipientPage.request.post(
		`../ocs/v2.php/apps/forms/api/v3/forms/${form.id}/favorite`,
		{ headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } },
	)
	expect(response.status()).toBe(403)
	await recipientPage.close()
})

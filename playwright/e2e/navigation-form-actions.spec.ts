/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, mergeTests } from '@playwright/test'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, appNavigationTest)

test('Closing the form actions with Escape returns the focus to their button', async ({
	page,
	appNavigation,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Team offsite' },
	})
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	await appNavigation.getOwnForm('Team offsite').focus()
	await page.keyboard.press('Tab')
	const actions = appNavigation.navigationLocator.getByRole('button', {
		name: 'Form actions',
	})
	await expect(actions).toBeFocused()
	await page.keyboard.press('Enter')
	await expect(page.getByRole('menu')).toBeVisible()
	await page.keyboard.press('Escape')

	await expect(page.getByRole('menu')).toBeHidden()
	await expect(actions).toBeFocused()
	await page.keyboard.press('Shift+Tab')
	await page.keyboard.press('Shift+Tab')
	await expect(actions).toBeHidden()
})

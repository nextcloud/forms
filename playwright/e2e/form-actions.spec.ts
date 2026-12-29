/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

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

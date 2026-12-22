/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect } from '@playwright/test'
import { test } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

test('The archived forms switch to a grid that stays after reloading', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Old survey' },
	})
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { state: 2 },
	})

	await page.goto('apps/forms/archived', { waitUntil: 'networkidle' })
	const list = page.getByRole('list', { name: 'Archived forms' })
	await expect(list.getByRole('link', { name: 'Old survey' })).toBeVisible()
	await expect(page.locator('.form-preview')).toHaveCount(0)

	await Promise.all([
		page.waitForResponse(/config\/users\/forms\/grid_view/),
		page.getByRole('button', { name: 'Switch to grid view' }).click(),
	])
	await expect(page.locator('.form-preview')).toHaveCount(1)

	await page.reload({ waitUntil: 'networkidle' })
	await expect(page.locator('.form-preview')).toHaveCount(1)
	await Promise.all([
		page.waitForResponse(/config\/users\/forms\/grid_view/),
		page.getByRole('button', { name: 'Switch to list view' }).click(),
	])
	await expect(page.locator('.form-preview')).toHaveCount(0)

	await page.reload({ waitUntil: 'networkidle' })
	await expect(
		page.getByRole('button', { name: 'Switch to grid view' }),
	).toBeVisible()
})

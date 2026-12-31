/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, mergeTests } from '@playwright/test'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, appNavigationTest)

/**
 * Create a form with the given title.
 *
 * @param request The request context of the logged-in user.
 * @param title The title of the form.
 */
async function createForm(
	request: Parameters<typeof api>[0],
	title: string,
): Promise<{ id: number; hash: string }> {
	const form = await api(request, 'POST', '/forms')
	await api(request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title },
	})
	return form
}

test('Moving a form to the trash can be undone', async ({ page, appNavigation }) => {
	await createForm(page.request, 'Event registration')
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	await appNavigation.clickFormAction('Event registration', 'Move to trash')

	await expect(appNavigation.getOwnForm('Event registration')).toBeHidden()
	await page.getByRole('button', { name: 'Undo' }).click()
	await expect(appNavigation.getOwnForm('Event registration')).toBeVisible()
	expect(await api(page.request, 'GET', '/forms?type=trashed')).toHaveLength(0)
})

test('A form in the trash can be restored from the list of deleted forms', async ({
	page,
	appNavigation,
}) => {
	const form = await createForm(page.request, 'Team feedback')
	await api(page.request, 'DELETE', `/forms/${form.id}`)
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	await page.getByRole('link', { name: 'Deleted forms' }).click()
	await page.waitForURL(/apps\/forms\/trash$/)
	const item = page
		.getByRole('list', { name: 'Deleted forms' })
		.getByRole('listitem')
		.filter({ hasText: 'Team feedback' })
	const date = item.getByTitle(/\d:\d{2}:\d{2}/)
	await expect(date).toHaveText('a few seconds ago')
	await expect(item.getByRole('link')).toHaveAccessibleName(
		/Deleted a few seconds ago/,
	)
	await page.setViewportSize({ width: 390, height: 844 })
	await expect(date).toHaveCSS('width', '1px')
	await page.setViewportSize({ width: 1280, height: 720 })
	await item.getByRole('button', { name: 'Restore Team feedback' }).click()

	await expect(item).toHaveCount(0)
	await expect(appNavigation.getOwnForm('Team feedback')).toBeVisible()
})

test('Deleting a form permanently asks for confirmation', async ({ page }) => {
	const form = await createForm(page.request, 'Old survey')
	await api(page.request, 'DELETE', `/forms/${form.id}`)
	await page.goto('apps/forms/trash', { waitUntil: 'networkidle' })

	const item = page
		.getByRole('list', { name: 'Deleted forms' })
		.getByRole('listitem')
		.filter({ hasText: 'Old survey' })
	await item.getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Delete form' }).click()
	const confirm = page
		.getByRole('dialog', { name: 'Delete permanently' })
		.getByRole('button', { name: 'Delete permanently' })
	await expect(confirm).toHaveClass(/button-vue--error/)
	await confirm.click()

	await expect(item).toHaveCount(0)
	await expect
		.poll(
			async () =>
				(await api(page.request, 'GET', '/forms?type=trashed')).length,
		)
		.toBe(0)
})

test('A form in the trash shows a notice instead of the form', async ({ page }) => {
	const form = await createForm(page.request, 'Archived poll')
	await api(page.request, 'DELETE', `/forms/${form.id}`)

	await page.goto(`apps/forms/${form.hash}`, { waitUntil: 'networkidle' })

	await expect(page.getByRole('note', { name: 'Form in the trash' })).toBeVisible()
	await page.getByRole('button', { name: 'Restore' }).click()
	await expect(page.getByRole('note', { name: 'Form in the trash' })).toBeHidden()
})

test('Deleting a form permanently from the navigation asks for confirmation', async ({
	page,
	appNavigation,
}) => {
	await createForm(page.request, 'Draft survey')
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	await appNavigation.clickFormAction('Draft survey', 'Delete form')
	const confirm = page
		.getByRole('dialog', { name: 'Delete permanently' })
		.getByRole('button', { name: 'Delete permanently' })
	await expect(confirm).toHaveClass(/button-vue--error/)
	await confirm.click()

	await expect(appNavigation.getOwnForm('Draft survey')).toBeHidden()
	expect(await api(page.request, 'GET', '/forms?type=trashed')).toHaveLength(0)
})

for (const { name, route } of [
	{ name: 'Archived forms', route: 'archived' },
	{ name: 'Deleted forms', route: 'trash' },
]) {
	test(`The titles in the list of ${name.toLowerCase()} are aligned with its heading`, async ({
		page,
	}) => {
		const form = await createForm(page.request, 'Old survey')
		if (route === 'archived') {
			await api(page.request, 'PATCH', `/forms/${form.id}`, {
				keyValuePairs: { state: 2 },
			})
		} else {
			await api(page.request, 'DELETE', `/forms/${form.id}`)
		}
		await page.goto(`apps/forms/${route}`, { waitUntil: 'networkidle' })

		const main = page.getByRole('main')
		const [heading, column, title] = await Promise.all(
			[
				main.getByRole('heading', { name, level: 2 }),
				main.getByText('Name', { exact: true }),
				main.getByRole('listitem').getByText('Old survey', { exact: true }),
			].map((locator) => locator.boundingBox()),
		)
		expect(column!.x).toBeCloseTo(heading!.x, 0)
		expect(title!.x).toBeCloseTo(heading!.x, 0)
	})
}

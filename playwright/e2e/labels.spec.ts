/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext } from '@playwright/test'

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect, mergeTests } from '@playwright/test'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'
import { AppNavigationSection } from '../support/sections/AppNavigationSection.ts'

const test = mergeTests(randomUserTest, appNavigationTest)

/**
 * Create forms with the given titles.
 *
 * @param request The request context of the owner.
 * @param titles The titles.
 * @return The ids of the forms.
 */
async function createForms(
	request: APIRequestContext,
	titles: string[],
): Promise<number[]> {
	const ids = []
	for (const title of titles) {
		const form = await api(request, 'POST', '/forms')
		await api(request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: { title },
		})
		ids.push(form.id)
	}
	return ids
}

test('A labelled form is listed under its label until the label is removed', async ({
	page,
	appNavigation,
}) => {
	await createForms(page.request, ['Team offsite', 'Budget review'])
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	await appNavigation.openFormLabels('Budget review')
	const newLabel = page.getByRole('textbox', { name: 'New label' })
	await newLabel.fill('Finance')
	await newLabel.press('Enter')
	await expect(
		page
			.getByRole('dialog', { name: 'Form actions' })
			.getByRole('checkbox', { name: 'Finance' }),
	).toBeChecked()
	await expect(appNavigation.getOwnForm('Budget review')).toBeVisible()
	await newLabel.press('Enter')
	await expect(page.getByText('Label names cannot be empty')).toBeVisible()
	await page.keyboard.press('Escape')

	await expect(
		appNavigation.getLabelForm('Finance', 'Budget review'),
	).toBeVisible()
	await expect(
		appNavigation.getLabelForm('Finance', 'Budget review'),
	).toBeFocused()
	await expect(appNavigation.getOwnForm('Budget review')).toBeHidden()
	await expect(appNavigation.ownFormsLocator).toHaveCount(1)

	await appNavigation.openFormLabels('Team offsite')
	await page
		.getByRole('dialog', { name: 'Form actions' })
		.getByText('Finance', { exact: true })
		.click()
	await page.keyboard.press('Escape')
	await expect(appNavigation.getLabelForms('Finance')).toHaveCount(2)

	await page.reload({ waitUntil: 'networkidle' })
	await expect(appNavigation.getLabelForms('Finance')).toHaveCount(2)

	await appNavigation.filterLocator.fill('offsite')
	await expect(appNavigation.getLabelForms('Finance')).toHaveCount(1)
	await appNavigation.filterLocator.fill('')

	await appNavigation.openFormLabels('Budget review')
	await page
		.getByRole('dialog', { name: 'Form actions' })
		.getByText('Finance', { exact: true })
		.click()
	await page.keyboard.press('Escape')
	await expect(appNavigation.getOwnForm('Budget review')).toBeVisible()
	await expect(appNavigation.getLabelForms('Finance')).toHaveCount(1)
})

test('A new form can be labelled right away', async ({ page, appNavigation }) => {
	await api(page.request, 'POST', '/labels', { name: 'Events' })
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await appNavigation.clickNewForm()

	await appNavigation.openFormLabels('New form')
	await expect(page.getByRole('checkbox', { name: 'Events' })).toBeVisible()
})

test('A form keeps its labels when saving new ones fails', async ({
	page,
	appNavigation,
}) => {
	await createForms(page.request, ['Team offsite'])
	await api(page.request, 'POST', '/labels', { name: 'Events' })
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await page.route('**/apps/forms/api/v3/forms/*/labels', (route) =>
		route.fulfill({ status: 500 }),
	)

	await appNavigation.openFormLabels('Team offsite')
	await page
		.getByRole('dialog', { name: 'Form actions' })
		.getByText('Events', { exact: true })
		.click()
	await page.keyboard.press('Escape')

	await expect(
		page.getByText('Could not change the labels of the form'),
	).toBeVisible()
	await expect(appNavigation.getOwnForm('Team offsite')).toBeVisible()
	await expect(appNavigation.getLabelForms('Events')).toHaveCount(0)
})

test('Labels can be renamed, moved and deleted', async ({ page, appNavigation }) => {
	const [offsite, budget] = await createForms(page.request, [
		'Team offsite',
		'Budget review',
	])
	const finance = await api(page.request, 'POST', '/labels', { name: 'Finance' })
	const events = await api(page.request, 'POST', '/labels', { name: 'Events' })
	await api(page.request, 'POST', '/labels', { name: 'Empty' })
	await api(page.request, 'PUT', `/forms/${budget}/labels`, {
		labelIds: [finance.id],
	})
	await api(page.request, 'PUT', `/forms/${offsite}/labels`, {
		labelIds: [events.id],
	})
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	const headings = appNavigation.navigationLocator.getByRole('heading', {
		level: 2,
	})
	await expect(headings).toHaveText(['Finance', 'Events', 'Empty', 'Your forms'])
	await appNavigation.filterLocator.fill('budget')
	await expect(headings).toHaveText(['Finance', 'Your forms'])
	await appNavigation.filterLocator.fill('')

	await appNavigation.clickLabelAction('Events', 'Move up')
	await expect(headings).toHaveText(['Events', 'Finance', 'Empty', 'Your forms'])
	await expect(
		appNavigation.navigationLocator.getByRole('button', {
			name: 'Actions for label Events',
		}),
	).toBeFocused()
	await page.reload({ waitUntil: 'networkidle' })
	await expect(headings).toHaveText(['Events', 'Finance', 'Empty', 'Your forms'])

	await appNavigation.navigationLocator
		.getByRole('button', { name: 'Actions for label Finance' })
		.click()
	await expect(page.getByRole('menuitem', { name: 'Rename label' })).toBeFocused()
	await page.getByRole('menuitem', { name: 'Rename label' }).click()
	await page.getByRole('button', { name: 'Back' }).click()
	await expect(page.getByRole('menuitem', { name: 'Rename label' })).toBeFocused()
	await page.getByRole('menuitem', { name: 'Rename label' }).click()
	const rename = page.getByRole('textbox', { name: 'Rename label' })
	await rename.fill('Money')
	await rename.press('Enter')
	await page.keyboard.press('Escape')
	await expect(appNavigation.getLabelForm('Money', 'Budget review')).toBeVisible()

	await appNavigation.clickLabelAction('Money', 'Delete label')
	await page
		.getByRole('dialog', { name: 'Delete label' })
		.getByRole('button', { name: 'Delete label' })
		.click()
	await expect(appNavigation.getOwnForm('Budget review')).toBeVisible()
	await expect(headings).toHaveText(['Events', 'Empty', 'Your forms'])
	await expect(
		appNavigation.navigationLocator.getByRole('button', {
			name: 'Empty',
			exact: true,
		}),
	).toBeFocused()
	expect(await api(page.request, 'GET', '/labels')).toMatchObject([
		{ id: events.id, name: 'Events' },
		{ name: 'Empty' },
	])
})

test('A shared form loses its labels when the share is deleted', async ({
	page,
	browser,
	baseURL,
}) => {
	const recipient = await createRandomUser()
	const [formId] = await createForms(page.request, ['Shared survey'])
	const shareData = { shareType: 0, shareWith: recipient.userId }
	const share = await api(
		page.request,
		'POST',
		`/forms/${formId}/shares`,
		shareData,
	)

	const recipientPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(recipientPage.request, recipient)
	const label = await api(recipientPage.request, 'POST', '/labels', {
		name: 'Inbox',
	})
	await api(recipientPage.request, 'PUT', `/forms/${formId}/labels`, {
		labelIds: [label.id],
	})
	const recipientNavigation = new AppNavigationSection(recipientPage)
	await recipientPage.goto('apps/forms', { waitUntil: 'networkidle' })
	await expect(
		recipientNavigation.getLabelForm('Inbox', 'Shared survey'),
	).toBeVisible()

	await api(page.request, 'DELETE', `/forms/${formId}/shares/${share.id}`)
	await recipientPage.reload({ waitUntil: 'networkidle' })
	await expect(recipientNavigation.getLabelForms('Inbox')).toHaveCount(0)

	await api(page.request, 'POST', `/forms/${formId}/shares`, shareData)
	const shared = await api(recipientPage.request, 'GET', '/forms?type=shared')
	expect(shared).toMatchObject([{ id: formId, labels: [] }])
	await recipientPage.close()
})

test('A form gets labels up to the limit', async ({ page, appNavigation }) => {
	const [offsite] = await createForms(page.request, ['Team offsite'])
	const labelIds: number[] = []
	for (let index = 1; index <= 21; index++) {
		const label = await api(page.request, 'POST', '/labels', {
			name: `Label ${index}`,
		})
		labelIds.push(label.id)
	}
	await api(page.request, 'PUT', `/forms/${offsite}/labels`, {
		labelIds: labelIds.slice(0, 20),
	})
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	const item = appNavigation.getLabelForms('Label 1')
	await item.hover()
	await item.getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Labels' }).click()
	const menu = page.getByRole('dialog', { name: 'Form actions' })
	const extra = menu.getByRole('checkbox', { name: 'Label 21' })
	await expect(extra).toBeEnabled()
	await menu.getByText('Label 21', { exact: true }).click()
	await expect(page.getByText('A form can have at most 20 labels')).toBeVisible()
	await expect(extra).not.toBeChecked()

	const newLabel = page.getByRole('textbox', { name: 'New label' })
	await newLabel.fill('Label 22')
	await newLabel.press('Enter')
	await expect(menu.getByRole('checkbox', { name: 'Label 22' })).not.toBeChecked()
	await expect(extra).not.toBeChecked()
})

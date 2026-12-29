/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext } from '@playwright/test'

import { runOcc } from '@nextcloud/e2e-test-server/docker'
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
	await newLabel.press('Enter')
	await expect(page.getByText('Label names cannot be empty')).toBeVisible()
	await newLabel.fill('Finance')
	await newLabel.press('Enter')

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
	await expect(appNavigation.getLabelForms('Finance')).toHaveCount(2)

	await page.reload({ waitUntil: 'networkidle' })
	await expect(appNavigation.getLabelForms('Finance')).toHaveCount(2)

	await appNavigation.filterLocator.fill('offsite')
	await expect(appNavigation.getLabelForms('Finance')).toHaveCount(1)
	await appNavigation.filterLocator.fill('FÏN')
	await expect(appNavigation.getLabelForms('Finance')).toHaveCount(2)
	await appNavigation.filterLocator.fill('')

	await appNavigation.openFormLabels('Budget review')
	await page
		.getByRole('dialog', { name: 'Form actions' })
		.getByText('Finance', { exact: true })
		.click()
	await expect(appNavigation.getOwnForm('Budget review')).toBeVisible()
	await expect(appNavigation.getLabelForms('Finance')).toHaveCount(1)

	await appNavigation.openFormLabels('Team offsite')
	await page
		.getByRole('dialog', { name: 'Form actions' })
		.getByText('Finance', { exact: true })
		.click()
	const headings = appNavigation.navigationLocator.getByRole('heading', {
		level: 2,
	})
	await expect(headings).toHaveText(['Your forms'])
	await expect(page.getByText('No forms with this label')).toBeHidden()

	await appNavigation.openFormLabels('Team offsite')
	await page
		.getByRole('dialog', { name: 'Form actions' })
		.getByText('Finance', { exact: true })
		.click()
	await expect(headings).toHaveText(['Finance', 'Your forms'])
	await expect(appNavigation.getLabelForm('Finance', 'Team offsite')).toBeVisible()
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
	await expect(headings).toHaveText(['Finance', 'Events'])
	await appNavigation.filterLocator.fill('budget')
	await expect(headings).toHaveText(['Finance'])
	await appNavigation.filterLocator.fill('')

	await appNavigation.clickLabelAction('Events', 'Move up')
	await expect(headings).toHaveText(['Events', 'Finance'])
	await expect(
		appNavigation.navigationLocator.getByRole('button', {
			name: 'Actions for label Events',
		}),
	).toBeFocused()
	await page.reload({ waitUntil: 'networkidle' })
	await expect(headings).toHaveText(['Events', 'Finance'])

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
	await expect(headings).toHaveText(['Events', 'Your forms'])
	await expect(
		appNavigation.navigationLocator.getByRole('button', {
			name: 'Your forms',
			exact: true,
		}),
	).toBeFocused()
	expect(await api(page.request, 'GET', '/labels')).toMatchObject([
		{ type: 'favorites' },
		{ id: events.id, name: 'Events' },
		{ name: 'Empty' },
		{ type: 'owned' },
		{ type: 'shared' },
	])
})

test('Built-in sections move between labels and stay collapsed for the account', async ({
	page,
	appNavigation,
}) => {
	const [offsite] = await createForms(page.request, [
		'Team offsite',
		'Budget review',
	])
	const events = await api(page.request, 'POST', '/labels', { name: 'Events' })
	await api(page.request, 'PUT', `/forms/${offsite}/labels`, {
		labelIds: [events.id],
	})
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	const headings = appNavigation.navigationLocator.getByRole('heading', {
		level: 2,
	})
	await expect(headings).toHaveText(['Events', 'Your forms'])

	await appNavigation.clickSectionAction('Your forms', 'Move up')
	await expect(headings).toHaveText(['Your forms', 'Events'])
	await expect(
		appNavigation.navigationLocator.getByRole('button', {
			name: 'Actions for section Your forms',
		}),
	).toBeFocused()
	await appNavigation.toggleSection('Events')
	await expect(appNavigation.getLabelForm('Events', 'Team offsite')).toBeHidden()

	await page.evaluate(() => localStorage.clear())
	await page.reload({ waitUntil: 'networkidle' })
	await expect(headings).toHaveText(['Your forms', 'Events'])
	await expect(appNavigation.getOwnForm('Budget review')).toBeVisible()
	await expect(appNavigation.getLabelForm('Events', 'Team offsite')).toBeHidden()

	const newLabel = await api(page.request, 'POST', '/labels', { name: 'Finance' })
	expect(await api(page.request, 'GET', '/labels')).toMatchObject([
		{ type: 'favorites', collapsed: false },
		{ type: 'owned', collapsed: false },
		{ id: events.id, type: 'custom', collapsed: true },
		{ id: newLabel.id, name: 'Finance', type: 'custom' },
		{ type: 'shared', collapsed: false },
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
	await runOcc([
		'background-job:worker',
		'--interval=0',
		'OCA\\Forms\\BackgroundJob\\CleanUpFormAccessJob',
	])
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

test('Labels can be created up to the limit, not counting the built-in sections', async ({
	page,
	appNavigation,
}) => {
	await createForms(page.request, ['Team offsite'])
	for (let index = 1; index < 100; index++) {
		await api(page.request, 'POST', '/labels', { name: `Label ${index}` })
	}
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	await appNavigation.openFormLabels('Team offsite')
	const newLabel = page.getByRole('textbox', { name: 'New label' })
	await newLabel.fill('Label 100')
	await newLabel.press('Enter')
	await expect(
		appNavigation.getLabelForm('Label 100', 'Team offsite'),
	).toBeFocused()

	await appNavigation.openFormLabels('Team offsite')
	await newLabel.fill('Label 101')
	await newLabel.press('Enter')
	await expect(page.getByText('You can have at most 100 labels')).toBeVisible()
	await expect(page.getByRole('checkbox', { name: 'Label 101' })).toHaveCount(0)
})

test('Creating a label after the labels failed to load keeps the built-in sections', async ({
	page,
	appNavigation,
}) => {
	await createForms(page.request, ['Team offsite', 'Budget review'])
	await page.route('**/apps/forms/api/v3/labels', (route) => route.abort(), {
		times: 1,
	})
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	await appNavigation.openFormLabels('Budget review')
	const newLabel = page.getByRole('textbox', { name: 'New label' })
	await newLabel.fill('Finance')
	await newLabel.press('Enter')
	await page.keyboard.press('Escape')

	await expect(
		appNavigation.getLabelForm('Finance', 'Budget review'),
	).toBeVisible()
	await expect(appNavigation.getOwnForm('Team offsite')).toBeVisible()
})

test('The filter lists the forms of a matching label under that label only', async ({
	page,
	appNavigation,
}) => {
	const [offsite] = await createForms(page.request, [
		'Team offsite',
		'Budget review',
	])
	const finance = await api(page.request, 'POST', '/labels', { name: 'Finance' })
	const events = await api(page.request, 'POST', '/labels', { name: 'Events' })
	await api(page.request, 'POST', '/labels', { name: 'Empty' })
	await api(page.request, 'PUT', `/forms/${offsite}/labels`, {
		labelIds: [finance.id, events.id],
	})
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	const headings = appNavigation.navigationLocator.getByRole('heading', {
		level: 2,
	})

	await appNavigation.filterLocator.fill('events')
	await expect(headings).toHaveText(['Events'])
	await expect(appNavigation.getLabelForms('Events')).toHaveCount(1)

	await appNavigation.filterLocator.fill('offsite')
	await expect(headings).toHaveText(['Finance', 'Events'])

	await appNavigation.filterLocator.fill('empty')
	await expect(headings).toHaveText(['Empty'])
	await expect(
		appNavigation.navigationLocator.getByText('No forms with this label'),
	).toBeVisible()
	await expect(appNavigation.navigationLocator.getByRole('status')).toHaveText('')

	await appNavigation.navigationLocator
		.getByRole('button', { name: 'Actions for label Empty' })
		.click()
	await page.getByRole('menuitem', { name: 'Rename label' }).click()
	const rename = page.getByRole('textbox', { name: 'Rename label' })
	await rename.fill('Unused')
	await rename.press('Enter')
	await expect(headings).toHaveCount(0)
	await expect(appNavigation.filterLocator).toBeFocused()
	await appNavigation.filterLocator.fill('')
	await expect(headings).toHaveText(['Finance', 'Events', 'Your forms'])
	await appNavigation.filterLocator.fill('unused')
	await appNavigation.navigationLocator
		.getByRole('button', { name: 'Actions for label Unused' })
		.click()
	await expect(page.getByRole('menuitem', { name: 'Rename label' })).toBeVisible()
	await page.keyboard.press('Escape')

	await appNavigation.filterLocator.fill('finance')
	await expect(headings).toHaveText(['Finance'])
	await appNavigation.clickLabelAction('Finance', 'Delete label')
	await page
		.getByRole('dialog', { name: 'Delete label' })
		.getByRole('button', { name: 'Delete label' })
		.click()
	await expect(headings).toHaveCount(0)
	await expect(appNavigation.filterLocator).toBeFocused()
})

test('The filter lists the forms whose title matches first under a matching label', async ({
	page,
	appNavigation,
}) => {
	const [registration, party] = await createForms(page.request, [
		'Event registration',
		'Summer party',
	])
	const events = await api(page.request, 'POST', '/labels', { name: 'Events' })
	for (const id of [registration, party]) {
		await api(page.request, 'PUT', `/forms/${id}/labels`, {
			labelIds: [events.id],
		})
	}
	const registrationChanged = (
		await api(page.request, 'GET', `/forms/${registration}`)
	).lastUpdated
	await expect
		.poll(async () => {
			await api(page.request, 'PATCH', `/forms/${party}`, {
				keyValuePairs: { title: 'Summer party' },
			})
			return (await api(page.request, 'GET', `/forms/${party}`)).lastUpdated
		})
		.toBeGreaterThan(registrationChanged)
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	await expect(appNavigation.getLabelForms('Events')).toHaveText([
		'Summer party',
		'Event registration',
	])
	await appNavigation.filterLocator.fill('event')
	await expect(appNavigation.getLabelForms('Events')).toHaveText([
		'Event registration',
		'Summer party',
	])
})

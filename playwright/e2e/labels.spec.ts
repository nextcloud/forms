/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Locator, Page } from '@playwright/test'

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

/**
 * @param page The page.
 * @return The rows of the labels view, without its header.
 */
function getLabelRows(page: Page): Locator {
	return page
		.getByRole('table', { name: 'Labels' })
		.locator('tbody')
		.getByRole('row')
}

test('A labelled form is listed under its label until the label is removed', async ({
	page,
	appNavigation,
}) => {
	const [offsite] = await createForms(page.request, [
		'Team offsite',
		'Budget review',
	])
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
	await Promise.all([
		page.waitForResponse(new RegExp(`/forms/${offsite}/labels$`)),
		page
			.getByRole('dialog', { name: 'Form actions' })
			.getByText('Finance', { exact: true })
			.click(),
	])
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

test('The focus returns to a form that could not be archived or deleted', async ({
	page,
	appNavigation,
}) => {
	await createForms(page.request, ['Team offsite', 'Budget review'])
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await page.route(/\/api\/v3\/forms\/\d+(\?trash=true)?$/, (route) =>
		route.fulfill({ status: 500, json: {} }),
	)

	await appNavigation.clickFormAction('Budget review', 'Archive form')
	await expect(
		page.getByText('Error changing archived state of form'),
	).toBeVisible()
	await expect(appNavigation.getOwnForm('Budget review')).toBeFocused()

	await appNavigation.clickFormAction('Team offsite', 'Move to trash')
	await expect(page.getByText('Error while deleting Team offsite')).toBeVisible()
	await expect(appNavigation.getOwnForm('Team offsite')).toBeFocused()
	await page.keyboard.press('Tab')
	await expect(
		appNavigation.ownFormsLocator
			.filter({ hasText: 'Team offsite' })
			.getByRole('button', { name: 'Form actions' }),
	).toBeFocused()
})

test('The focus stays in the section in which a form with several labels is archived or deleted', async ({
	page,
	appNavigation,
}) => {
	const [offsite, summit, party] = await createForms(page.request, [
		'Team offsite',
		'Summit',
		'Summer party',
	])
	const events = await api(page.request, 'POST', '/labels', { name: 'Events' })
	const travel = await api(page.request, 'POST', '/labels', { name: 'Travel' })
	for (const id of [offsite, summit]) {
		await api(page.request, 'PUT', `/forms/${id}/labels`, {
			labelIds: [events.id, travel.id],
		})
	}
	await api(page.request, 'PUT', `/forms/${party}/labels`, {
		labelIds: [travel.id],
	})
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	for (const [name, action] of [
		['Team offsite', 'Archive form'],
		['Summit', 'Move to trash'],
	]) {
		const item = appNavigation.getLabelForms('Travel').filter({ hasText: name })
		await item.hover()
		await item.getByRole('button', { name: 'Form actions' }).click()
		await page.getByRole('menuitem', { name: action }).click()
		await expect(
			appNavigation.getLabelForms('Travel').locator('a:focus'),
		).toBeVisible()
	}
})

test('Cancelling a deletion returns the focus to the label or form', async ({
	page,
	appNavigation,
}) => {
	const forms = await createForms(page.request, ['Team offsite', 'Summer party'])
	const events = await api(page.request, 'POST', '/labels', { name: 'Events' })
	for (const id of forms) {
		await api(page.request, 'PUT', `/forms/${id}/labels`, {
			labelIds: [events.id],
		})
	}
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	const cancel = page.getByRole('dialog').getByRole('button', { name: 'Cancel' })

	await appNavigation.clickLabelAction('Events', 'Delete label')
	await expect(cancel).toBeFocused()
	await cancel.press('Enter')
	await expect(
		appNavigation.navigationLocator.getByRole('button', {
			name: 'Actions for label Events',
		}),
	).toBeFocused()

	await appNavigation.clickFormAction('Team offsite', 'Delete form')
	await expect(cancel).toBeFocused()
	await cancel.press('Enter')
	await expect(appNavigation.getLabelForm('Events', 'Team offsite')).toBeFocused()

	await appNavigation.clickFormAction('Team offsite', 'Delete form')
	await expect(cancel).toBeFocused()
	await page.getByRole('button', { name: 'Delete permanently' }).press('Enter')
	await expect(appNavigation.getLabelForm('Events', 'Summer party')).toBeFocused()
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

	await Promise.all([
		page.waitForResponse(/\/labels\/order$/),
		appNavigation.clickLabelAction('Events', 'Move up'),
	])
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

	await Promise.all([
		page.waitForResponse(/\/labels\/order$/),
		appNavigation.clickSectionAction('Your forms', 'Move up'),
	])
	await expect(headings).toHaveText(['Your forms', 'Events'])
	await expect(
		appNavigation.navigationLocator.getByRole('button', {
			name: 'Actions for section Your forms',
		}),
	).toBeFocused()
	await Promise.all([
		page.waitForResponse(/\/labels\/\d+\/collapsed$/),
		appNavigation.toggleSection('Events'),
	])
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

test('The labels view creates, lists, renames and deletes labels', async ({
	page,
	appNavigation,
}) => {
	const [offsite, trashed] = await createForms(page.request, [
		'Team offsite',
		'Old survey',
	])
	const finance = await api(page.request, 'POST', '/labels', { name: 'Finance' })
	for (const id of [offsite, trashed]) {
		await api(page.request, 'PUT', `/forms/${id}/labels`, {
			labelIds: [finance.id],
		})
	}
	await api(page.request, 'DELETE', `/forms/${trashed}`)
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await appNavigation.openLabels()
	const main = page.getByRole('main')
	const items = getLabelRows(page)
	await expect(items).toHaveText([/Finance\s*2 forms/])

	const newLabel = main.getByRole('textbox', { name: 'New label' })
	await newLabel.fill('Unused')
	await newLabel.press('Enter')
	await expect(items).toHaveText([/Finance\s*2 forms/, /Unused\s*0 forms/])
	await expect(main.getByRole('status')).toHaveText('Label Unused created')
	await expect(newLabel).toBeFocused()
	await expect(newLabel).toHaveValue('')

	const rename = main.getByRole('textbox', { name: 'Rename label' })
	await main.getByRole('button', { name: 'Rename label Finance' }).click()
	await expect(rename).toBeFocused()
	await rename.fill('Dropped')
	await rename.press('Escape')
	await expect(
		main.getByRole('button', { name: 'Rename label Finance' }),
	).toBeFocused()
	await main.getByRole('button', { name: 'Rename label Finance' }).click()
	await expect(rename).toHaveValue('Finance')
	await rename.fill('unused')
	await rename.press('Enter')
	await expect(
		page.getByText('A label named "unused" already exists'),
	).toBeVisible()
	await rename.fill('Money')
	await rename.press('Enter')
	await expect(
		main.getByRole('button', { name: 'Rename label Money' }),
	).toBeFocused()
	await expect(appNavigation.getLabelForm('Money', 'Team offsite')).toBeVisible()

	const confirm = page
		.getByRole('dialog', { name: 'Delete label' })
		.getByRole('button', { name: 'Delete label' })
	await main.getByRole('button', { name: 'Rename label Money' }).click()
	await main.getByRole('button', { name: 'Delete label Unused' }).click()
	await confirm.click()
	await expect(items).toHaveCount(1)
	await expect(rename).toBeFocused()
	await rename.press('Escape')
	await expect(
		main.getByRole('button', { name: 'Rename label Money' }),
	).toBeFocused()

	await main.getByRole('button', { name: 'Delete label Money' }).click()
	await confirm.click()
	await expect(main.getByText('No labels yet')).toBeVisible()
	await expect(
		main.getByRole('heading', { name: 'Labels', level: 2 }),
	).toBeFocused()
	await expect(appNavigation.getOwnForm('Team offsite')).toBeVisible()

	await page.reload({ waitUntil: 'networkidle' })
	await expect(main.getByText('No labels yet')).toBeVisible()
})

test('The labels view keeps the focus and what is typed while labels are saved', async ({
	page,
}) => {
	await api(page.request, 'POST', '/labels', { name: 'Finance' })
	await page.goto('apps/forms/labels', { waitUntil: 'networkidle' })
	const main = page.getByRole('main')
	const newLabel = main.getByRole('textbox', { name: 'New label' })
	const create = main.getByRole('button', { name: 'Create label' })
	const status = main.getByRole('status')
	const rename = main.getByRole('textbox', { name: 'Rename label' })
	const requests: (() => void)[] = []
	await page.route(/\/api\/v3\/labels(\/\d+)?$/, async (route) => {
		await new Promise<void>((resolve) => requests.push(resolve))
		await route.continue()
	})
	const answerRequest = async () => {
		await expect.poll(() => requests.length).toBe(1)
		requests.shift()!()
	}

	for (const name of ['Events', 'Travel']) {
		await newLabel.fill(name)
		await newLabel.press('Tab')
		await create.press('Enter')
		await expect(status).toHaveText('')
		await answerRequest()
		await expect(status).toHaveText(`Label ${name} created`)
		await expect(create).toBeFocused()
	}
	await newLabel.fill('Hiring')
	await newLabel.press('Enter')
	await newLabel.fill('Sales')
	await answerRequest()
	await expect(status).toHaveText('Label Hiring created')
	await expect(newLabel).toHaveValue('Sales')

	for (const [name, newName] of [
		['Events', 'Parties'],
		['Travel', 'Trips'],
	]) {
		await main.getByRole('button', { name: `Rename label ${name}` }).click()
		await rename.fill(newName)
		await rename.press('Enter')
	}
	await expect.poll(() => requests.length).toBe(2)
	requests.splice(0).forEach((answer) => answer())
	await expect(
		main.getByRole('button', { name: 'Rename label Parties' }),
	).toBeVisible()
	await expect(
		main.getByRole('button', { name: 'Rename label Trips' }),
	).toBeFocused()

	await main.getByRole('button', { name: 'Rename label Trips' }).click()
	await rename.fill('Travel')
	await rename.press('Enter')
	await rename.fill('Journeys')
	const saved = page.waitForResponse(/\/api\/v3\/labels\/\d+$/)
	await answerRequest()
	await saved
	await expect(rename).toHaveValue('Journeys')
	await rename.press('Escape')
	await expect(
		main.getByRole('button', { name: 'Rename label Travel' }),
	).toBeFocused()

	await main.getByRole('button', { name: 'Rename label Finance' }).click()
	await rename.fill('Money')
	await rename.dispatchEvent('keydown', { key: 'Escape', isComposing: true })
	await expect(rename).toHaveValue('Money')
	await rename.press('Enter')
	await newLabel.focus()
	await answerRequest()
	await expect(
		main.getByRole('button', { name: 'Rename label Money' }),
	).toBeVisible()
	await expect(newLabel).toBeFocused()

	await page.unrouteAll()
	await page.route(/\/api\/v3\/labels\/\d+$/, (route) =>
		route.fulfill({ status: 500, json: {} }),
	)
	await main.getByRole('button', { name: 'Rename label Money' }).click()
	await rename.fill('Finance')
	await rename.press('Tab')
	await main.getByRole('button', { name: 'Save' }).press('Enter')
	await expect(page.getByText('Could not rename the label "Money"')).toBeVisible()
	await expect(main.getByRole('button', { name: 'Save' })).toBeFocused()
})

test('The labels view sorts the labels and keeps the focus', async ({ page }) => {
	const [offsite, party] = await createForms(page.request, [
		'Team offsite',
		'Summer party',
	])
	const ids: number[] = []
	for (const name of ['Travel', 'Events', 'Zoo', 'Finance']) {
		ids.push((await api(page.request, 'POST', '/labels', { name })).id)
	}
	await api(page.request, 'PUT', `/forms/${offsite}/labels`, {
		labelIds: [ids[0], ids[1]],
	})
	await api(page.request, 'PUT', `/forms/${party}/labels`, {
		labelIds: [ids[0]],
	})
	await page.goto('apps/forms/labels', { waitUntil: 'networkidle' })
	const main = page.getByRole('main')
	const names = getLabelRows(page).getByRole('rowheader')
	const nameColumn = main.getByRole('columnheader', { name: 'Name' })
	const formsColumn = main.getByRole('columnheader', { name: 'Forms' })
	await expect(names).toHaveText(['Travel', 'Events', 'Zoo', 'Finance'])
	await expect(nameColumn).toHaveAttribute('aria-sort', 'none')
	const sortIcon = nameColumn.locator('.button-vue__icon')
	await expect(sortIcon).toHaveCSS('opacity', '0')

	const sortByForms = formsColumn.getByRole('button')
	await sortByForms.press('Enter')
	await expect(names).toHaveText(['Zoo', 'Finance', 'Events', 'Travel'])
	await expect(formsColumn).toHaveAttribute('aria-sort', 'ascending')
	await sortByForms.press('Enter')
	await expect(names).toHaveText(['Travel', 'Events', 'Zoo', 'Finance'])
	await expect(formsColumn).toHaveAttribute('aria-sort', 'descending')
	await expect(sortByForms).toBeFocused()

	await nameColumn.getByRole('button').click()
	await expect(names).toHaveText(['Events', 'Finance', 'Travel', 'Zoo'])
	await expect(nameColumn).toHaveAttribute('aria-sort', 'ascending')
	await expect(formsColumn).toHaveAttribute('aria-sort', 'none')
	await expect(sortIcon).toHaveCSS('opacity', '1')

	const rename = main.getByRole('textbox', { name: 'Rename label' })
	await main.getByRole('button', { name: 'Rename label Events' }).click()
	await rename.fill('Workshops')
	await rename.press('Enter')
	await expect(names).toHaveText(['Finance', 'Travel', 'Workshops', 'Zoo'])
	await expect(
		main.getByRole('button', { name: 'Rename label Workshops' }),
	).toBeFocused()

	let save = (): void => {}
	const typed = new Promise<void>((resolve) => {
		save = resolve
	})
	await page.route(/\/api\/v3\/labels\/\d+$/, async (route) => {
		await typed
		await route.continue()
	})
	await main.getByRole('button', { name: 'Rename label Workshops' }).click()
	await rename.fill('Events')
	await rename.press('Enter')
	await rename.fill('Meetings')
	save()
	await expect(getLabelRows(page).first().getByRole('textbox')).toBeFocused()
	await expect(rename).toHaveValue('Meetings')
	await rename.press('Escape')
	await page.unrouteAll()

	await sortByForms.click()
	await expect(names).toHaveText(['Zoo', 'Finance', 'Events', 'Travel'])
	const confirm = page
		.getByRole('dialog', { name: 'Delete label' })
		.getByRole('button', { name: 'Delete label' })
	await main.getByRole('button', { name: 'Delete label Zoo' }).click()
	await confirm.click()
	await expect(names).toHaveText(['Finance', 'Events', 'Travel'])
	await expect(
		main.getByRole('button', { name: 'Rename label Finance' }),
	).toBeFocused()
})

test('The labels view shows a label name next to its icon in any text direction', async ({
	page,
}) => {
	const names = ['Finance', 'اللوجستيات']
	for (const name of names) {
		await api(page.request, 'POST', '/labels', { name })
	}
	await page.goto('apps/forms/labels', { waitUntil: 'networkidle' })
	const [latin, arabic] = await Promise.all(
		names.map((name) =>
			getLabelRows(page).getByText(name, { exact: true }).boundingBox(),
		),
	)
	expect(latin!.x).toBe(arabic!.x)
})

test('The labels view tells that the labels could not be loaded', async ({
	page,
}) => {
	await api(page.request, 'POST', '/labels', { name: 'Finance' })
	await page.route(/\/api\/v3\/labels$/, (route) =>
		route.fulfill({ status: 500, json: {} }),
	)
	await page.goto('apps/forms/labels', { waitUntil: 'networkidle' })
	const main = page.getByRole('main')
	await expect(
		main.getByText('An error occurred while loading the labels'),
	).toBeVisible()
	await expect(main.getByText('No labels yet')).toBeHidden()
})

test('A long label name does not cover the actions of its section', async ({
	page,
	appNavigation,
}) => {
	const [offsite] = await createForms(page.request, ['Team offsite'])
	const names = [
		'Donaudampfschifffahrtsgesellschaft',
		'Customer satisfaction surveys 2026',
	]
	const labelIds = []
	for (const name of names) {
		labelIds.push((await api(page.request, 'POST', '/labels', { name })).id)
	}
	await api(page.request, 'PUT', `/forms/${offsite}/labels`, { labelIds })
	await page.goto('apps/forms', { waitUntil: 'networkidle' })

	for (const filter of ['', 'offsite']) {
		await appNavigation.filterLocator.fill(filter)
		for (const name of names) {
			const actions = await appNavigation.navigationLocator
				.getByRole('button', { name: `Actions for label ${name}` })
				.boundingBox()
			const textEnd = await appNavigation.navigationLocator
				.getByRole('heading', { name })
				.getByText(name)
				.evaluate((element) => {
					const range = document.createRange()
					range.selectNodeContents(element)
					return range.getBoundingClientRect().right
				})
			expect(textEnd).toBeLessThanOrEqual(actions!.x)
		}
	}
})

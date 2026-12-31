/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest)

/**
 * Create a form with the given title.
 *
 * @param page The page.
 * @param title The title.
 * @return The id of the form.
 */
async function createForm(page: Page, title: string): Promise<number> {
	const { id } = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${id}`, { keyValuePairs: { title } })
	return id
}

/**
 * @param page The page.
 * @return The cards to create a form from.
 */
function getCards(page: Page): Locator {
	return page
		.getByRole('list', { name: 'Create a new form' })
		.getByRole('listitem')
}

/**
 * @param page The page.
 * @return The recent forms.
 */
function getRecentForms(page: Page): Locator {
	return page.getByRole('list', { name: 'Recent forms' }).getByRole('listitem')
}

/**
 * @param page The page.
 * @return The recent responses.
 */
function getRecentResponses(page: Page): Locator {
	return page.getByRole('list', { name: 'Recent responses' }).getByRole('listitem')
}

test('The overview lists the ten most recent forms and no archived ones', async ({
	page,
	appNavigation,
}) => {
	for (let number = 1; number <= 11; number++) {
		await createForm(page, `Survey ${number}`)
	}
	const archived = await createForm(page, 'Old survey')
	await api(page.request, 'PATCH', `/forms/${archived}`, {
		keyValuePairs: { state: 2 },
	})

	await page.goto('apps/forms')
	await expect(page).toHaveTitle(/Overview/)
	await expect(getRecentForms(page)).toHaveCount(10)
	await expect(getRecentForms(page).getByText('Old survey')).toHaveCount(0)

	await getRecentForms(page).getByRole('link').first().click()
	await expect(page).toHaveURL(/apps\/forms\/.+/)
	await appNavigation.navigationLocator
		.getByRole('link', { name: 'Overview' })
		.click()
	await expect(page).toHaveURL(/apps\/forms\/$/)
	await expect(getRecentForms(page)).toHaveCount(10)
})

test('The overview switches to the recent responses', async ({
	page,
	browser,
	baseURL,
	appNavigation,
}) => {
	const recipient = await createRandomUser()
	const own = await createForm(page, 'Own survey')
	await api(page.request, 'PATCH', `/forms/${own}`, {
		keyValuePairs: { isAnonymous: true },
	})
	const withResults = await createForm(page, 'With results')
	const withoutResults = await createForm(page, 'Without results')
	const shareWith = recipient.userId
	await api(page.request, 'POST', `/forms/${withResults}/shares`, {
		shareType: 0,
		shareWith,
		permissions: ['submit', 'results'],
	})
	await api(page.request, 'POST', `/forms/${withoutResults}/shares`, {
		shareType: 0,
		shareWith,
	})
	for (const id of [own, withResults, withoutResults]) {
		await api(page.request, 'POST', `/forms/${id}/submissions`, { answers: {} })
	}

	await page.goto('apps/forms')
	await expect(getRecentForms(page)).toHaveCount(3)
	await page
		.getByRole('radio', { name: 'Recent responses' })
		.click({ force: true })
	await expect(page).toHaveURL(/apps\/forms\/responses$/)
	await page.getByRole('radio', { name: 'Recent responses' }).focus()
	await page.keyboard.press('ArrowLeft')
	await expect(getRecentForms(page)).toHaveCount(3)
	await expect(page.getByRole('radio', { name: 'Recent forms' })).toBeFocused()
	await page.keyboard.press('ArrowRight')
	await expect(page).toHaveURL(/apps\/forms\/responses$/)
	await expect(page.getByRole('radio', { name: 'Recent responses' })).toBeFocused()
	await expect(getRecentResponses(page)).toHaveCount(3)
	const anonymous = getRecentResponses(page).filter({ hasText: 'Anonymous' })
	await expect(anonymous.getByTitle('Own survey')).toBeVisible()
	await expect(anonymous.locator('img[src*="/avatar/guest/%3F/"]')).toBeVisible()
	await expect(
		getRecentResponses(page).locator('img[src*="/avatar/"]:visible'),
	).toHaveCount(3)
	await expect(page.getByText('Respondent', { exact: true })).toBeVisible()
	await expect(anonymous.getByTitle(/\d:\d{2}:\d{2}/)).toBeVisible()
	await expect(anonymous.getByRole('link')).toHaveAccessibleName(
		/Submitted a few seconds ago/,
	)
	await page.setViewportSize({ width: 390, height: 844 })
	await expect(page.getByText('Respondent', { exact: true })).toBeHidden()
	await expect(anonymous.locator('.nc-datetime')).toBeVisible()
	await expect(anonymous.getByTitle('Own survey')).toBeVisible()
	await expect(anonymous.getByRole('link')).toHaveAccessibleName(
		/Submitted seconds ago/,
	)
	await expect(anonymous.locator('img[src*="/avatar/guest/%3F/"]')).toBeVisible()
	await page.setViewportSize({ width: 1280, height: 720 })
	await expect(
		appNavigation.navigationLocator.getByRole('link', { name: 'Overview' }),
	).toHaveAttribute('aria-current', 'page')
	await page.goBack()
	await expect(getRecentForms(page)).toHaveCount(3)

	const recipientPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(recipientPage.request, recipient)
	await api(
		recipientPage.request,
		'POST',
		`/forms/${withoutResults}/submissions`,
		{ answers: {} },
	)
	await recipientPage.goto('apps/forms/responses')
	await expect(getRecentResponses(recipientPage)).toHaveCount(1)
	await expect(getRecentResponses(recipientPage)).toContainText('With results')
	await getRecentResponses(recipientPage).getByRole('link').click()
	await expect(recipientPage).toHaveURL(/\/results\/responses$/)
	await expect(
		recipientPage.getByRole('heading', { name: 'With results' }),
	).toBeVisible()
	await recipientPage.close()
})

test('The recent responses follow the forms while the app is open', async ({
	page,
	browser,
	baseURL,
}) => {
	const recipient = await createRandomUser()
	const recipientPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(recipientPage.request, recipient)
	const own = await createForm(recipientPage, 'Own survey')
	await api(recipientPage.request, 'POST', `/forms/${own}/submissions`, {
		answers: {},
	})
	await recipientPage.goto('apps/forms')
	await expect(getRecentForms(recipientPage)).toHaveCount(1)

	const shared = await createForm(page, 'Shared later')
	await api(page.request, 'POST', `/forms/${shared}/shares`, {
		shareType: 0,
		shareWith: recipient.userId,
		permissions: ['submit', 'results'],
	})
	await api(page.request, 'POST', `/forms/${shared}/submissions`, { answers: {} })
	await recipientPage
		.getByRole('radio', { name: 'Recent responses' })
		.click({ force: true })
	await expect(getRecentResponses(recipientPage)).toHaveCount(2)

	const item = recipientPage.locator(`[data-form-id="${own}"]`)
	await item.hover()
	await item.getByRole('button', { name: 'Form actions' }).click()
	await recipientPage.getByRole('menuitem', { name: 'Archive form' }).click()
	await expect(getRecentResponses(recipientPage)).toHaveCount(1)
	await expect(getRecentResponses(recipientPage)).toContainText('Shared later')
	await getRecentResponses(recipientPage).getByRole('link').click()
	await expect(
		recipientPage.getByRole('heading', { name: 'Shared later' }),
	).toBeVisible()
	await recipientPage.close()
})

test('A recent response opens the results the user got access to meanwhile', async ({
	page,
	browser,
	baseURL,
}) => {
	const recipient = await createRandomUser()
	const recipientPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(recipientPage.request, recipient)
	const form = await createForm(page, 'Results later')
	const share = (await api(page.request, 'POST', `/forms/${form}/shares`, {
		shareType: 0,
		shareWith: recipient.userId,
		permissions: ['submit'],
	})) as { id: number }
	await api(page.request, 'POST', `/forms/${form}/submissions`, { answers: {} })
	await recipientPage.goto('apps/forms')
	await expect(getRecentForms(recipientPage)).toHaveCount(1)

	await api(page.request, 'PATCH', `/forms/${form}/shares/${share.id}`, {
		keyValuePairs: { permissions: ['submit', 'results'] },
	})
	await recipientPage
		.getByRole('radio', { name: 'Recent responses' })
		.click({ force: true })
	await getRecentResponses(recipientPage).getByRole('link').click()
	await expect(
		recipientPage.getByRole('heading', { name: 'Results later' }),
	).toBeVisible()
	await recipientPage.close()
})

test('The recent responses return with a form restored from the trash', async ({
	page,
}) => {
	const form = await createForm(page, 'Survey')
	await api(page.request, 'POST', `/forms/${form}/submissions`, { answers: {} })
	await page.goto('apps/forms')
	const item = getRecentForms(page)
	await item.hover()
	await item.getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Move to trash' }).click()
	await expect(getRecentForms(page)).toHaveCount(0)
	const undo = page.getByRole('button', { name: 'Undo' })
	await expect(undo).toBeVisible()

	await page
		.getByRole('radio', { name: 'Recent responses' })
		.click({ force: true })
	await expect(page.getByText('No recent responses')).toBeVisible()
	await undo.click()
	await expect(getRecentResponses(page)).toHaveCount(1)
})

test('Older responses move up when the form with the newest ones is archived', async ({
	page,
}) => {
	for (const title of ['Quiet survey', 'Busy survey']) {
		const id = await createForm(page, title)
		await api(page.request, 'POST', `/forms/${id}/submissions`, { answers: {} })
	}
	await page.route(/\/api\/v3\/submissions/, (route) =>
		route.continue({
			url: route.request().url().replace('limit=50', 'limit=1'),
		}),
	)
	await page.goto('apps/forms/responses')
	await expect(getRecentResponses(page)).toContainText(['Busy survey'])

	const item = page.locator('[data-form-id]').filter({ hasText: 'Busy survey' })
	await item.hover()
	await item.getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Archive form' }).click()
	await expect(getRecentResponses(page)).toContainText(['Quiet survey'])
})

test('The recent responses tell if there are none or they cannot be loaded', async ({
	page,
}) => {
	await createForm(page, 'Survey')
	await page.goto('apps/forms/responses')
	await expect(page).toHaveTitle(/^Recent responses/)
	await expect(
		page.getByRole('status').filter({ hasText: 'No recent responses' }),
	).toBeVisible()

	await page.route(/\/api\/v3\/submissions/, (route) =>
		route.fulfill({ status: 500 }),
	)
	await page.reload()
	await expect(page.getByRole('alert')).toContainText(
		'Could not load the recent responses',
	)
})

test('The recent forms switch to a grid', async ({ page }) => {
	await createForm(page, 'Survey')
	await page.goto('apps/forms')

	await expect(getRecentForms(page)).toHaveCount(1)
	const date = getRecentForms(page).getByTitle(/\d:\d{2}:\d{2}/)
	await expect(date).toHaveText('a few seconds ago')
	await expect(getRecentForms(page).getByRole('link')).toHaveAccessibleName(
		/Modified a few seconds ago/,
	)
	const preview = getRecentForms(page).locator('.form-preview')
	const thumbnail = await preview.boundingBox()
	expect(thumbnail!.width).toBe(24)
	expect(thumbnail!.height).toBe(24)

	await page.getByRole('button', { name: 'Switch to grid view' }).click()
	await expect
		.poll(async () => (await preview.boundingBox())!.width)
		.toBeGreaterThan(100)
	await expect(date).toHaveText('a few seconds ago')
})

test('The lists load the header image as a small square', async ({ page }) => {
	const id = await createForm(page, 'Party')
	await api(page.request, 'PATCH', `/forms/${id}`, {
		keyValuePairs: { headerImage: { library: 'nextcloud-party.webp' } },
	})
	await api(page.request, 'POST', `/forms/${id}/submissions`, { answers: {} })
	await page.goto('apps/forms')

	const image = getRecentForms(page).locator('.form-preview img')
	await expect(image).toHaveAttribute('src', /\/nextcloud-party\.webp\/thumbnail$/)
	await expect
		.poll(() =>
			image.evaluate((element: HTMLImageElement) => [
				element.naturalWidth,
				element.naturalHeight,
			]),
		)
		.toEqual([200, 200])

	await page.getByRole('button', { name: 'Switch to grid view' }).click()
	await expect(image).toHaveAttribute('src', /\/nextcloud-party\.webp\/preview$/)

	await page.goto('apps/forms/responses')
	await expect(
		getRecentResponses(page).locator('.form-preview img'),
	).toHaveAttribute('src', /\/nextcloud-party\.webp\/thumbnail$/)
})

test('The recent forms tell how they are shared', async ({
	page,
	browser,
	baseURL,
}) => {
	const recipient = await createRandomUser()
	await createForm(page, 'Private')
	const linked = await createForm(page, 'Linked')
	await api(page.request, 'POST', `/forms/${linked}/shares`, { shareType: 3 })
	const shared = await createForm(page, 'Direct')
	await api(page.request, 'POST', `/forms/${shared}/shares`, {
		shareType: 0,
		shareWith: recipient.userId,
	})
	const open = await createForm(page, 'Open')
	await api(page.request, 'PATCH', `/forms/${open}`, {
		keyValuePairs: { access: { permitAllUsers: true, showToAllUsers: false } },
	})

	await page.goto('apps/forms')
	const getSharing = (title: string) =>
		getRecentForms(page).filter({ hasText: title }).locator('.form-sharing')
	await expect(getSharing('Private')).toHaveText('')
	for (const [title, description] of [
		['Linked', 'Shared by link'],
		['Direct', 'Shared with accounts'],
		['Open', 'Shared with all accounts'],
	]) {
		await expect(getSharing(title)).toHaveAttribute('title', description)
	}

	const recipientPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(recipientPage.request, recipient)
	await recipientPage.goto('apps/forms')
	const received = getRecentForms(recipientPage).filter({ hasText: 'Direct' })
	await expect(received.locator('.form-sharing')).toHaveAttribute(
		'title',
		/^Shared by /,
	)
	await expect(received.locator('.avatardiv')).toBeVisible()
	await recipientPage.close()
})

test('Deleting a recent form moves the focus to the next one', async ({ page }) => {
	for (const title of ['Survey 1', 'Survey 2']) {
		await createForm(page, title)
	}
	await page.goto('apps/forms')

	const first = getRecentForms(page).first()
	await first.hover()
	await first.getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Delete form' }).click()
	await page
		.getByRole('dialog', { name: 'Delete permanently' })
		.getByRole('button', { name: 'Delete permanently' })
		.click()
	await expect(getRecentForms(page)).toHaveCount(1)
	await expect(getRecentForms(page).getByRole('link')).toBeFocused()
})

test('Archiving a recent form moves the focus to the next one', async ({ page }) => {
	for (const title of ['Survey 1', 'Survey 2']) {
		await createForm(page, title)
	}
	await page.goto('apps/forms')

	const first = getRecentForms(page).first()
	await first.hover()
	await first.getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Archive form' }).click()
	await expect(getRecentForms(page)).toHaveCount(1)
	await expect(getRecentForms(page).getByRole('link')).toBeFocused()
})

test('Archiving the only recent form moves the focus to the shown list', async ({
	page,
}) => {
	await createForm(page, 'Survey')
	await page.goto('apps/forms')

	const only = getRecentForms(page)
	await only.hover()
	await only.getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Archive form' }).click()
	await expect(page.getByText('No recent forms')).toBeVisible()
	await expect(page.getByRole('radio', { name: 'Recent forms' })).toBeFocused()
})

test('The recent forms leave out the responses and the date on a narrow screen', async ({
	page,
}) => {
	await createForm(page, 'Survey')
	await page.goto('apps/forms')
	const responses = getRecentForms(page).getByText('0 responses')
	const date = getRecentForms(page).locator('.app-navigation-form__date')
	await expect(responses).toBeVisible()
	await expect(date).toBeVisible()

	await page.setViewportSize({ width: 390, height: 844 })
	await expect(responses).toHaveCSS('width', '1px')
	await expect(date).toHaveCSS('width', '1px')
	await expect(getRecentForms(page).getByRole('link')).toHaveAccessibleName(
		/Modified a few seconds ago/,
	)
})

test('The overview offers the four most recent templates', async ({
	page,
	appNavigation,
	form,
}) => {
	for (const title of ['Ants', 'Bees', 'Cats', 'Dogs', 'Eels']) {
		const id = await createForm(page, title)
		await api(page.request, 'POST', `/forms/${id}/template`)
	}

	await page.setViewportSize({ width: 1920, height: 900 })
	await page.goto('apps/forms')
	await expect(getCards(page)).toHaveCount(6)
	await expect(getCards(page).first()).toHaveText('Blank form')
	await expect(getCards(page).last()).toHaveText('All templates')

	await getCards(page).getByRole('button', { name: 'All templates' }).click()
	const picker = page.getByRole('dialog', { name: 'New form' })
	await expect(picker.getByRole('listitem')).toHaveText([
		'Blank form',
		'Ants',
		'Bees',
		'Cats',
		'Dogs',
		'Eels',
	])
	await page.keyboard.press('Escape')
	await expect(picker).toBeHidden()

	const title = await getCards(page).nth(1).innerText()
	await getCards(page).getByRole('button', { name: title }).click()
	await expect(form.titleField).toHaveValue(`${title} (2)`)
	await expect(appNavigation.ownFormsLocator).toHaveCount(6)
})

test('The row of templates leaves out templates without room', async ({ page }) => {
	for (const title of ['Ants', 'Bees', 'Cats', 'Dogs']) {
		const id = await createForm(page, title)
		await api(page.request, 'POST', `/forms/${id}/template`)
	}

	await page.goto('apps/forms')
	for (const [width, count] of [
		[2560, 6],
		[1280, 4],
		[390, 2],
	]) {
		await page.setViewportSize({ width, height: 900 })
		await expect(getCards(page)).toHaveCount(count)
		await expect(getCards(page).first()).toHaveText('Blank form')
		await expect(getCards(page).last()).toHaveText('All templates')
	}
})

test('A double click on the blank card creates one form', async ({
	page,
	appNavigation,
	form,
}) => {
	const id = await createForm(page, 'Pets')
	await api(page.request, 'POST', `/forms/${id}/template`)

	await page.goto('apps/forms')
	await getCards(page).getByRole('button', { name: 'Blank form' }).dblclick()
	await expect(form.titleField).toHaveValue('')
	await expect(appNavigation.ownFormsLocator).toHaveCount(2)
})

test('The blank card creates one form while the editor loads', async ({
	page,
	appNavigation,
	form,
}) => {
	const id = await createForm(page, 'Pets')
	await api(page.request, 'POST', `/forms/${id}/template`)
	let loadEditor = (): void => {}
	const clicked = new Promise<void>((resolve) => {
		loadEditor = resolve
	})
	await page.route(/\/js\/Create-[^/]+\.mjs$/, async (route) => {
		await clicked
		await route.continue()
	})

	await page.goto('apps/forms')
	const blank = getCards(page).getByRole('button', { name: 'Blank form' })
	await blank.click()
	await expect(appNavigation.ownFormsLocator).toHaveCount(2)
	await blank.click()
	loadEditor()
	await expect(form.titleField).toHaveValue('')
	await expect(appNavigation.ownFormsLocator).toHaveCount(2)
})

test('Without templates the overview offers a blank form and the import', async ({
	page,
	form,
}) => {
	await createForm(page, 'Survey')
	let sendTemplates = (): void => {}
	const checked = new Promise<void>((resolve) => {
		sendTemplates = resolve
	})
	await page.route(/\/api\/v3\/templates\?/, async (route) => {
		await checked
		await route.continue()
	})

	await page.setViewportSize({ width: 390, height: 844 })
	await page.goto('apps/forms')
	await expect(getRecentForms(page)).toHaveCount(1)
	await expect(getCards(page)).toHaveText(['Blank form'])
	const position = await getRecentForms(page).boundingBox()
	sendTemplates()
	await expect(getCards(page)).toHaveText(['Blank form', 'Import form'])
	expect(await getRecentForms(page).boundingBox()).toEqual(position)
	await expect(page.getByRole('button', { name: 'Hide templates' })).toHaveCount(0)

	const importCard = getCards(page).getByRole('button', { name: 'Import form' })
	const fileChooser = page.waitForEvent('filechooser')
	await importCard.click()
	await (
		await fileChooser
	).setFiles({
		name: 'survey.form.json',
		mimeType: 'application/json',
		buffer: Buffer.from('no form'),
	})
	await expect(page.getByText('This is not a form file.').first()).toBeVisible()
	await expect(importCard).toBeFocused()

	await getCards(page).getByRole('button', { name: 'Blank form' }).click()
	await expect(form.titleField).toHaveValue('')
})

test('A template saved in the overview shows up there', async ({ page }) => {
	await createForm(page, 'Pets')
	await page.goto('apps/forms')
	await expect(getRecentForms(page)).toHaveCount(1)
	await expect(getCards(page)).toHaveText(['Blank form', 'Import form'])

	await getRecentForms(page).hover()
	await getRecentForms(page).getByRole('button', { name: 'Form actions' }).click()
	await page.getByRole('menuitem', { name: 'Save as template' }).click()
	await expect(getCards(page)).toHaveText(['Blank form', 'Pets', 'All templates'])
})

test('A template that cannot be used shows why and is no longer offered', async ({
	page,
}) => {
	const id = await createForm(page, 'Pets')
	await api(page.request, 'POST', `/forms/${id}/template`)
	await page.goto('apps/forms')
	const pets = getCards(page).getByRole('button', { name: 'Pets' })

	const answer = async (status: number, message: string) => {
		await page.route('**/api/v3/templates/*/forms', (route) =>
			route.fulfill({
				status,
				json: { ocs: { meta: { message }, data: [] } },
			}),
		)
		await pets.press('Enter')
	}
	await answer(403, 'Forbidden')
	await expect(
		page.getByText('Unable to create a form from this template'),
	).toBeVisible()
	await expect(pets).toBeFocused()

	const allTemplates = getCards(page).getByRole('button', {
		name: 'All templates',
	})
	await allTemplates.press('Enter')
	await page.getByRole('dialog').getByRole('button', { name: 'Pets' }).click()
	await expect(page.getByRole('dialog')).toHaveCount(0)
	await expect(allTemplates).toBeFocused()

	await page.route(/\/api\/v3\/templates\?/, async (route) => {
		const response = await route.fetch()
		const json = await response.json()
		json.ocs.data[0].title = 'Zoo'
		json.ocs.data[0].id++
		await route.fulfill({ response, json })
	})
	await answer(400, 'The form file is broken')
	await expect(page.getByText('The form file is broken')).toBeVisible()
	await expect(pets).toHaveCount(0)
	await expect(
		getCards(page).getByRole('button', { name: 'Blank form' }),
	).toBeFocused()

	await page.route(/\/api\/v3\/templates\?/, (route) =>
		route.fulfill({ json: { ocs: { meta: {}, data: [] } } }),
	)
	await getCards(page).getByRole('button', { name: 'Zoo' }).press('Enter')
	await expect(getCards(page)).toHaveText(['Blank form', 'Import form'])
	await expect(
		getCards(page).getByRole('button', { name: 'Blank form' }),
	).toBeFocused()
})

test('The overview offers templates if a page of a form is not allowed', async ({
	page,
	browser,
	baseURL,
}) => {
	const recipient = await createRandomUser()
	const recipientPage = await browser.newPage({
		baseURL,
		storageState: undefined,
	})
	await login(recipientPage.request, recipient)
	const template = await createForm(recipientPage, 'Pets')
	await api(recipientPage.request, 'POST', `/forms/${template}/template`)

	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 0,
		shareWith: recipient.userId,
		permissions: ['submit'],
	})

	await recipientPage.goto(`apps/forms/${form.hash}/results`)
	await expect(getRecentForms(recipientPage)).toHaveCount(2)
	await expect(getCards(recipientPage)).toHaveText([
		'Blank form',
		'Pets',
		'All templates',
	])
	expect(recipientPage.url()).toContain(form.hash)
	await recipientPage.close()
})

test('A long title of a template is cut off', async ({ page }) => {
	const title = 'Registration for the summer party '.repeat(5).trim()
	const id = await createForm(page, title)
	await api(page.request, 'POST', `/forms/${id}/template`)

	await page.goto('apps/forms')
	const picker = page.getByRole('dialog', { name: 'New form' })
	for (const [cards, lines] of [
		[getCards(page), '2'],
		[picker, '3'],
	] as const) {
		const card = cards.getByRole('button', { name: title })
		await expect(card).toHaveAttribute('title', title)
		const text = card.getByText(title)
		await expect(text).toHaveCSS('-webkit-line-clamp', lines)
		expect(
			await text.evaluate(
				(element) => element.scrollHeight > element.clientHeight,
			),
		).toBe(true)
		if (cards !== picker) {
			await cards.getByRole('button', { name: 'All templates' }).click()
		}
	}
})

test('Hidden templates stay hidden after reloading', async ({ page }) => {
	const id = await createForm(page, 'Pets')
	await api(page.request, 'POST', `/forms/${id}/template`)

	await page.goto('apps/forms')
	await expect(getCards(page)).toHaveCount(3)
	await Promise.all([
		page.waitForResponse(
			(response) =>
				/config\/users\/forms\/hide_templates/.test(response.url())
				&& response.ok(),
		),
		page.getByRole('button', { name: 'Hide templates' }).click(),
	])
	await expect(getCards(page)).toHaveCount(0)

	let requests = 0
	await page.route(/\/api\/v3\/templates/, (route) => {
		requests++
		return route.continue()
	})
	await page.reload({ waitUntil: 'networkidle' })
	expect(requests).toBe(0)
	await page.getByRole('button', { name: 'Show templates' }).click()
	await expect(getCards(page)).toHaveCount(3)
})

test('Hidden templates leave buttons to create and import a form', async ({
	page,
}) => {
	const id = await createForm(page, 'Pets')
	await api(page.request, 'POST', `/forms/${id}/template`)

	await page.goto('apps/forms')
	const overview = page.getByRole('main')
	const newForm = overview.getByRole('button', { name: 'New form' })
	const importForm = overview.getByRole('button', { name: 'Import form' })
	await expect(getCards(page)).toHaveCount(3)
	await expect(newForm).toHaveCount(0)
	await expect(importForm).toHaveCount(0)
	await page.getByRole('button', { name: 'Hide templates' }).click()

	await newForm.click()
	const picker = page.getByRole('dialog', { name: 'New form' })
	await expect(picker.getByRole('listitem')).toHaveText(['Blank form', 'Pets'])
	await page.keyboard.press('Escape')
	await expect(picker).toBeHidden()
	await expect(newForm).toBeFocused()

	const fileChooser = page.waitForEvent('filechooser')
	await importForm.click()
	await fileChooser

	await page.getByRole('button', { name: 'Show templates' }).click()
	await expect(getCards(page)).toHaveCount(3)
	await expect(newForm).toHaveCount(0)
})

test('The overview works if the templates cannot be loaded', async ({ page }) => {
	await createForm(page, 'Survey')
	await page.route(/\/api\/v3\/templates/, (route) =>
		route.fulfill({ status: 500 }),
	)

	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await expect(getRecentForms(page)).toHaveCount(1)
	await expect(getCards(page)).toHaveText(['Blank form', 'Import form'])
	await expect(page.getByText('Unable to load the templates')).toHaveCount(0)
})

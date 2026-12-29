/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest)

/**
 * Save the form with the given title as a template.
 *
 * @param page The page.
 * @param save Opens the menu entry.
 * @return The path of the template named in the confirmation.
 */
async function saved(page: Page, save: () => Promise<void>): Promise<string> {
	const response = page.waitForResponse(
		(candidate) =>
			candidate.request().method() === 'POST'
			&& /\/forms\/\d+\/template/.test(candidate.url()),
	)
	await save()
	expect((await response).status()).toBe(201)
	const { path } = (await (await response).json()).ocs.data
	await expect(page.getByText('Template saved to').first()).toBeVisible()
	return path
}

/**
 * @param page The page.
 * @return The dialog to choose a template.
 */
function getPicker(page: Page): Locator {
	return page.getByRole('dialog', { name: 'New form' })
}

test.beforeEach(async ({ page }) => {
	await page.goto('apps/forms')
	await page.waitForURL(/apps\/forms\/$/)
})

test('Without templates a new form starts blank', async ({
	page,
	appNavigation,
	form,
}) => {
	await appNavigation.clickNewForm()

	await expect(form.titleField).toBeVisible()
	await expect(getPicker(page)).toBeHidden()
})

test('Loading the templates is shown and creates no form if it fails', async ({
	page,
	appNavigation,
	form,
}) => {
	let fail = () => {}
	const failing = new Promise<void>((resolve) => {
		fail = resolve
	})
	await page.route(/\/api\/v3\/templates$/, async (route) => {
		await failing
		await route.fulfill({ status: 500 })
	})

	await appNavigation.newFormLocator.click()
	await expect(appNavigation.newFormLocator).toHaveAttribute('aria-busy', 'true')
	fail()

	await expect(
		page.getByText('Unable to load the templates').first(),
	).toBeVisible()
	await expect(getPicker(page).getByRole('listitem')).toHaveText(['Blank form'])
	await expect(page).toHaveURL(/apps\/forms\/$/)
	await expect(appNavigation.newFormLocator).not.toHaveAttribute(
		'aria-busy',
		'true',
	)

	await getPicker(page).getByRole('button', { name: 'Blank form' }).click()
	await expect(form.titleField).toHaveValue('')
	await expect(appNavigation.ownFormsLocator).toHaveCount(1)
})

test('Save a form as a template and create a form from it', async ({
	page,
	appNavigation,
	form,
}) => {
	await appNavigation.clickNewForm()
	await form.fillTitle('Pets')
	await form.addQuestion(QuestionType.Dropdown)
	const [question] = await form.getQuestions()
	await question.fillTitle('Which pet?')
	await question.addAnswer('Cat')

	const save = () => appNavigation.clickFormAction('Pets', 'Save as template')
	expect(await saved(page, save)).toMatch(/\/Pets\.form\.json$/)
	expect(await saved(page, save)).toMatch(/\/Pets \(2\)\.form\.json$/)

	await appNavigation.newFormLocator.click()
	const picker = getPicker(page)
	await expect(picker.getByRole('listitem')).toHaveCount(3)
	await expect(picker.getByRole('listitem').first()).toHaveText('Blank form')
	await picker.getByRole('button', { name: 'Pets (2)' }).click()

	await expect(picker).toBeHidden()
	await expect(form.titleField).toHaveValue('Pets (2)')
	await expect(
		page.getByRole('textbox', { name: 'Title of question number 1' }),
	).toHaveValue('Which pet?')
	await expect(appNavigation.ownFormsLocator).toHaveCount(2)
})

test('Create a blank form or none from the picker', async ({
	page,
	appNavigation,
	form,
}) => {
	await appNavigation.clickNewForm()
	await form.fillTitle('Pets')
	await saved(page, () =>
		appNavigation.clickFormAction('Pets', 'Save as template'),
	)

	await appNavigation.newFormLocator.click()
	await expect(getPicker(page)).toBeVisible()
	await page.keyboard.press('Escape')
	await expect(getPicker(page)).toBeHidden()
	await expect(appNavigation.ownFormsLocator).toHaveCount(1)

	await appNavigation.newFormLocator.click()
	await getPicker(page).getByRole('button', { name: 'Blank form' }).click()
	await expect(form.titleField).toHaveValue('')
	await expect(appNavigation.ownFormsLocator).toHaveCount(2)
})

test('The picker tells that not all templates may be shown', async ({
	page,
	appNavigation,
}) => {
	const hint = getPicker(page).getByText('At most 100 templates are shown')
	for (const count of [99, 100]) {
		await page.route(/\/api\/v3\/templates$/, (route) =>
			route.fulfill({
				json: {
					ocs: {
						data: Array.from({ length: count }, (_, id) => ({
							id,
							name: `Survey ${id}`,
							title: `Survey ${id}`,
							headerImage: null,
							color: null,
							parts: [],
						})),
					},
				},
			}),
		)
		await appNavigation.newFormLocator.click()
		await expect(getPicker(page).getByRole('listitem')).toHaveCount(count + 1)
		await expect(hint).toHaveCount(count === 100 ? 1 : 0)
		await page.keyboard.press('Escape')
		await expect(getPicker(page)).toBeHidden()
	}
})

test('Optional parts are chosen when saving and when creating', async ({
	page,
	appNavigation,
	form,
}) => {
	await appNavigation.clickNewForm()
	await form.fillTitle('Pets')
	await appNavigation.openFormLabels('Pets')
	await page.getByRole('textbox', { name: 'New label' }).fill('Animals')
	await page.keyboard.press('Enter')
	await expect(appNavigation.getLabelForm('Animals', 'Pets')).toBeVisible()
	await page.keyboard.press('Escape')

	await saved(page, async () => {
		await appNavigation.clickFormAction('Pets', 'Save as template')
		const dialog = page.getByRole('dialog', { name: 'Save as template' })
		await expect(dialog.getByRole('checkbox')).toHaveCount(1)
		await dialog.getByRole('checkbox', { name: 'Labels' }).check({ force: true })
		await dialog.getByRole('button', { name: 'Save' }).click()
	})

	await appNavigation.newFormLocator.click()
	await getPicker(page).getByRole('button', { name: 'Pets' }).click()
	const parts = page
		.getByRole('dialog', { name: 'New form' })
		.filter({ has: page.getByRole('checkbox', { name: 'Labels' }) })
	await expect(parts.getByRole('checkbox', { name: 'Labels' })).not.toBeChecked()
	await parts.getByRole('checkbox', { name: 'Labels' }).check({ force: true })
	await parts.getByRole('button', { name: 'Create form' }).click()

	await expect(appNavigation.getLabelForm('Animals', 'Pets (2)')).toBeVisible()
})

test('A confirmation email that is not allowed cannot be applied', async ({
	page,
	appNavigation,
}) => {
	const template = {
		id: 1,
		name: 'Pets',
		title: 'Pets',
		color: null,
		headerImage: null,
		parts: ['confirmationMail', 'labels'],
	}
	await page.route(/\/api\/v3\/templates$/, (route) =>
		route.fulfill({ json: { ocs: { data: [template] } } }),
	)

	await appNavigation.newFormLocator.click()
	await getPicker(page).getByRole('button', { name: 'Pets' }).click()

	const email = page.getByRole('checkbox', { name: 'Confirmation email' })
	await expect(email).toBeDisabled()
	await expect(email).toHaveAccessibleDescription('Not allowed on this server')
	await expect(page.getByRole('checkbox', { name: 'Labels' })).toBeEnabled()
})

for (const { count, width } of [
	{ count: 2, width: 600 },
	{ count: 3, width: 900 },
]) {
	test(`The picker with ${count} templates is ${width}px wide and shortens long titles`, async ({
		page,
		appNavigation,
	}) => {
		const title = 'Registration for the yearly event '.repeat(7).trim()
		const templates = Array.from({ length: count }, (_, index) => ({
			id: index + 1,
			name: `Pets ${index}`,
			title: index === 0 ? title : `Pets ${index}`,
			color: null,
			headerImage: null,
			parts: [],
		}))
		await page.route(/\/api\/v3\/templates$/, (route) =>
			route.fulfill({ json: { ocs: { data: templates } } }),
		)

		await appNavigation.newFormLocator.click()
		const picker = getPicker(page)
		await expect(picker.getByRole('listitem')).toHaveCount(count + 1)
		await expect(picker.locator('.modal-container')).toHaveCSS(
			'width',
			`${width}px`,
		)

		const card = picker.getByRole('button', { name: title })
		await expect(card).toHaveAttribute('title', title)
		const [visible, full] = await card
			.getByText(title)
			.evaluate((text) => [text.clientHeight, text.scrollHeight])
		expect(visible).toBeLessThan(full)
	})
}

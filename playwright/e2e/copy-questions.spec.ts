/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect } from '@playwright/test'
import { test } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

/**
 * Create a form with questions
 *
 * @param page the current page
 * @param title the title of the form
 * @param questions the type, text and optional technical name of each question
 */
async function createForm(
	page: Page,
	title: string,
	questions: [string, string, string?][],
) {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title },
	})
	const created = []
	for (const [type, text, name] of questions) {
		const question = await api(
			page.request,
			'POST',
			`/forms/${form.id}/questions`,
			{ type, text },
		)
		if (name) {
			await api(
				page.request,
				'PATCH',
				`/forms/${form.id}/questions/${question.id}`,
				{ keyValuePairs: { name } },
			)
		}
		created.push(question)
	}
	return { form, questions: created }
}

/**
 * Open the copy dialog from an add menu when the only other form is the one to copy from
 *
 * @param page the current page
 * @param menuName the name of the button of the add menu
 * @param source the title of the form to copy from
 */
async function openCopyDialog(page: Page, menuName: string, source: string) {
	await page.getByRole('button', { name: menuName }).click()
	await page.getByRole('menuitem', { name: 'Copy from another form' }).click()
	const dialog = page.getByRole('dialog', { name: 'Copy from another form' })
	await expect(dialog.getByText(source, { exact: true })).toBeVisible()
	await expect(dialog.getByRole('combobox', { name: 'Copy from' })).toHaveCount(0)
	return dialog
}

test('Copying questions copies them with a free technical name and reports removed jumps', async ({
	page,
}) => {
	const source = await createForm(page, 'Team offsite', [
		['multiple_unique', 'How will you travel?'],
		['short', 'Your e-mail address', 'email'],
		['long', 'Comments'],
	])
	const travel = source.questions[0]
	const options = await api(
		page.request,
		'POST',
		`/forms/${source.form.id}/questions/${travel.id}/options`,
		{ optionTexts: ['Train', 'Plane'] },
	)
	await api(
		page.request,
		'PATCH',
		`/forms/${source.form.id}/questions/${travel.id}`,
		{
			keyValuePairs: {
				extraSettings: {
					goTo: [
						{ option: options[0].correlationId, target: 'submit' },
						{
							option: options[1].correlationId,
							target: source.questions[2].correlationId,
						},
					],
				},
			},
		},
	)
	const target = await createForm(page, 'Spring offsite', [
		['short', 'E-mail', 'email'],
	])
	await page.goto(`apps/forms/${target.form.hash}/edit`)

	const dialog = await openCopyDialog(page, 'Add a question', 'Team offsite')
	const copy = dialog.getByRole('button', { name: 'Copy' })
	await expect(copy).toBeDisabled()
	await expect(
		dialog.getByRole('combobox', {
			name: 'Paste into',
		}),
	).toHaveCount(0)
	await dialog.getByText('How will you travel?').click()
	await dialog.getByText('Your e-mail address').click()
	await copy.click()

	await expect(
		page.getByRole('status').filter({
			hasText:
				'Jumps to questions that are not in this form were removed. Please review the jumps.',
		}),
	).toBeVisible()
	await expect(dialog).toHaveCount(0)
	await expect(
		page.getByRole('textbox', { name: 'Title of question number 2' }),
	).toHaveValue('How will you travel?')
	await expect(
		page.getByRole('textbox', { name: 'Title of question number 3' }),
	).toHaveValue('Your e-mail address')

	const { questions } = await api(page.request, 'GET', `/forms/${target.form.id}`)
	expect(questions.map(({ name }) => name)).toEqual(['email', '', 'email_2'])
	expect(questions[1].correlationId).toBe(travel.correlationId)
	expect(questions[1].extraSettings.goTo).toEqual([
		{ option: options[0].correlationId, target: 'submit' },
	])
})

test('Copying questions from the add menu of a section pastes them at the end of that section', async ({
	page,
}) => {
	await createForm(page, 'Team offsite', [['short', 'Arrival date']])
	const target = await createForm(page, 'Spring offsite', [
		['section', 'About you'],
		['short', 'Your name'],
		['section', 'Schedule'],
		['short', 'Preferred day'],
	])
	await page.goto(`apps/forms/${target.form.hash}/edit`)

	const dialog = await openCopyDialog(
		page,
		'Insert question after question 1',
		'Team offsite',
	)
	await expect(
		dialog
			.getByRole('combobox', { name: 'Paste into' })
			.locator('option:checked'),
	).toHaveText('About you')
	await dialog.getByText('Arrival date').click()
	await dialog.getByRole('button', { name: 'Copy' }).click()
	await expect(dialog).toHaveCount(0)

	const { questions } = await api(page.request, 'GET', `/forms/${target.form.id}`)
	expect(questions.map(({ text }) => text)).toEqual([
		'About you',
		'Your name',
		'Arrival date',
		'Schedule',
		'Preferred day',
	])
})

test('Copying questions into a form with one section names it and pastes them at its end', async ({
	page,
}) => {
	await createForm(page, 'Team offsite', [['short', 'Arrival date']])
	const target = await createForm(page, 'Spring offsite', [
		['section', 'About you'],
		['short', 'Your name'],
	])
	await page.goto(`apps/forms/${target.form.hash}/edit`)

	const dialog = await openCopyDialog(
		page,
		'Insert question after question 1',
		'Team offsite',
	)
	await dialog.getByText('Arrival date').click()
	await expect(dialog.getByRole('combobox', { name: 'Paste into' })).toHaveCount(0)
	await expect(dialog.getByText('About you', { exact: true })).toBeVisible()
	await expect(
		dialog.getByRole('button', { name: 'Copy' }),
	).toHaveAccessibleDescription('Copy from Team offsite Paste into About you')
	await dialog.getByRole('button', { name: 'Copy' }).click()
	await expect(dialog).toHaveCount(0)

	const { questions } = await api(page.request, 'GET', `/forms/${target.form.id}`)
	expect(questions.map(({ text }) => text)).toEqual([
		'About you',
		'Your name',
		'Arrival date',
	])
})

test('Copying questions from the add menu between questions of a form without sections pastes them there', async ({
	page,
}) => {
	await createForm(page, 'Team offsite', [['short', 'Arrival date']])
	const target = await createForm(page, 'Spring offsite', [
		['short', 'Your name'],
		['short', 'Preferred day'],
	])
	await page.goto(`apps/forms/${target.form.hash}/edit`)

	const dialog = await openCopyDialog(
		page,
		'Insert question after question 1',
		'Team offsite',
	)
	await dialog.getByText('Arrival date').click()
	await dialog.getByRole('button', { name: 'Copy' }).click()
	await expect(dialog).toHaveCount(0)

	await expect(
		page.getByRole('textbox', { name: 'Title of question number 2' }),
	).toHaveValue('Arrival date')
	const { questions } = await api(page.request, 'GET', `/forms/${target.form.id}`)
	expect(questions.map(({ text }) => text)).toEqual([
		'Your name',
		'Arrival date',
		'Preferred day',
	])
})

test('Copying a section into a form without sections adds the leading section first', async ({
	page,
}) => {
	await createForm(page, 'Team offsite', [
		['section', 'Travel'],
		['short', 'How will you travel?'],
	])
	const target = await createForm(page, 'Spring offsite', [['short', 'Your name']])
	await page.goto(`apps/forms/${target.form.hash}/edit`)

	const dialog = await openCopyDialog(page, 'Add a question', 'Team offsite')
	await dialog.getByText('Select all').click()
	await dialog.getByRole('button', { name: 'Copy' }).click()
	await expect(dialog).toHaveCount(0)

	await expect(
		page.getByRole('listitem', { name: 'Section number 2' }),
	).toBeVisible()
	await expect(
		page.getByRole('textbox', { name: 'Title of question number 1' }),
	).toHaveValue('Your name')
	await expect(
		page.getByRole('textbox', { name: 'Title of question number 2' }),
	).toHaveValue('How will you travel?')
	const { questions } = await api(page.request, 'GET', `/forms/${target.form.id}`)
	expect(questions.map(({ type, text }) => `${type}:${text}`)).toEqual([
		'section:',
		'short:Your name',
		'section:Travel',
		'short:How will you travel?',
	])
})

for (const [status, outcome, sections] of [
	[400, 'removes the added section, closes and loads the form again', 0],
	[504, 'keeps the added section, closes and loads the form again', 1],
] as const) {
	test(`Copying a section that fails with ${status} ${outcome}`, async ({
		page,
	}) => {
		await createForm(page, 'Team offsite', [
			['section', 'Travel'],
			['short', 'How will you travel?'],
		])
		const target = await createForm(page, 'Spring offsite', [
			['short', 'Your name'],
		])
		await page.route('**/questions/copy', (route) =>
			route.fulfill({ status, body: '' }),
		)
		await page.goto(`apps/forms/${target.form.hash}/edit`)

		const dialog = await openCopyDialog(page, 'Add a question', 'Team offsite')
		await dialog.getByText('Select all').click()
		await dialog.getByRole('button', { name: 'Copy' }).click()
		await expect(
			page.getByText('Could not copy the questions', { exact: true }),
		).toBeVisible()
		await expect(dialog).toHaveCount(0)

		await expect
			.poll(
				async () =>
					(await api(page.request, 'GET', `/forms/${target.form.id}`))
						.questions.length,
			)
			.toBe(1 + sections)
		await expect(
			page.getByRole('listitem', { name: 'Section number 1' }),
		).toHaveCount(sections)
	})
}

test('Copying questions offers the forms shared with the user for editing', async ({
	page,
	browser,
	baseURL,
}) => {
	const me = await (
		await page.request.get('../ocs/v2.php/cloud/user?format=json', {
			headers: { 'OCS-APIRequest': 'true' },
		})
	).json()
	const owner = await createRandomUser()
	const ownerPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(ownerPage.request, owner)
	for (const [title, permissions] of [
		['Shared for editing', ['submit', 'edit']],
		['Shared for answering', ['submit']],
	] as const) {
		const { form } = await createForm(ownerPage, title, [
			['short', `Question of ${title}`],
		])
		await api(ownerPage.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 0,
			shareWith: me.ocs.data.id,
			permissions,
		})
	}
	await ownerPage.close()
	const target = await createForm(page, 'Spring offsite', [])
	await page.goto(`apps/forms/${target.form.hash}/edit`)

	await page.getByRole('button', { name: 'Add a question' }).click()
	await page.getByRole('menuitem', { name: 'Copy from another form' }).click()
	const dialog = page.getByRole('dialog', { name: 'Copy from another form' })
	await expect(
		dialog.getByText('Shared for editing', { exact: true }),
	).toBeVisible()
	await expect(dialog.getByText('Question of Shared for editing')).toBeVisible()
	await expect(dialog.getByText('Shared for answering')).toHaveCount(0)
})

test('Copying questions without another form says there is nothing to copy from', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await page.goto(`apps/forms/${form.hash}/edit`)

	await page.getByRole('button', { name: 'Add a question' }).click()
	await page.getByRole('menuitem', { name: 'Copy from another form' }).click()
	await expect(
		page
			.getByRole('dialog', { name: 'Copy from another form' })
			.getByText('No other forms to copy from'),
	).toBeVisible()
})

test('Copying questions from a form without questions announces that there is nothing to copy', async ({
	page,
}) => {
	await createForm(page, 'Empty form', [])
	const target = await createForm(page, 'Spring offsite', [])
	await page.goto(`apps/forms/${target.form.hash}/edit`)

	const dialog = await openCopyDialog(page, 'Add a question', 'Empty form')

	await expect(dialog.getByRole('status')).toHaveText(
		'That form has no questions to copy.',
	)
})

test('An open copy dialog closes when the editor shows another form', async ({
	page,
}) => {
	await createForm(page, 'Team offsite', [['short', 'Your e-mail address']])
	const first = await createForm(page, 'Spring offsite', [])
	await page.goto(`apps/forms/${first.form.hash}/edit`)
	await page
		.getByRole('navigation', { name: 'Forms navigation' })
		.getByRole('button', { name: 'New form' })
		.click()
	await page.waitForURL((url) => !url.href.includes(first.form.hash))
	await page.getByRole('button', { name: 'Add a question' }).click()
	await page.getByRole('menuitem', { name: 'Copy from another form' }).click()
	await expect(
		page
			.getByRole('dialog', { name: 'Copy from another form' })
			.getByRole('combobox', { name: 'Copy from' }),
	).toBeVisible()

	await page.goBack()

	await expect(page).toHaveURL(new RegExp(`${first.form.hash}/edit`))
	await expect(
		page.getByRole('dialog', { name: 'Copy from another form' }),
	).toHaveCount(0)
})

test('Copying a question to another form pastes it at the end of the chosen section and keeps the original', async ({
	page,
}) => {
	const source = await createForm(page, 'Team offsite', [
		['short', 'Your e-mail address', 'email'],
	])
	const target = await createForm(page, 'Spring offsite', [
		['section', 'About you'],
		['short', 'E-mail', 'email'],
		['section', 'Schedule'],
		['date', 'Arrival date'],
	])
	await createForm(page, 'Autumn offsite', [])
	const archived = await createForm(page, 'Old survey', [])
	await api(page.request, 'PATCH', `/forms/${archived.form.id}`, {
		keyValuePairs: { state: 2 },
	})
	await page.goto(`apps/forms/${source.form.hash}/edit`)

	await page
		.getByRole('listitem', { name: 'Question number 1' })
		.getByRole('button', { name: 'Actions', exact: true })
		.click()
	await page.getByRole('button', { name: 'Copy to another form' }).click()
	const dialog = page.getByRole('dialog', { name: 'Copy to another form' })
	const form = dialog.getByRole('combobox', { name: 'Copy to' })
	await expect(form.locator('option')).toHaveCount(3)
	await expect(form.locator('option', { hasText: 'Old survey' })).toHaveCount(0)
	const copy = dialog.getByRole('button', { name: 'Copy' })
	await expect(copy).toBeDisabled()
	await form.selectOption({ label: 'Spring offsite' })
	const section = dialog.getByRole('combobox', { name: 'Paste into' })
	await expect(section.locator('option:checked')).toHaveText('Schedule')
	await section.selectOption({ label: 'About you' })
	await copy.click()

	await expect(
		page.getByRole('status').filter({ hasText: 'Copied to "Spring offsite".' }),
	).toBeVisible()
	await expect(dialog).toHaveCount(0)
	const { questions } = await api(page.request, 'GET', `/forms/${target.form.id}`)
	expect(questions.map(({ text, name }) => [text, name])).toEqual([
		['About you', ''],
		['E-mail', 'email'],
		['Your e-mail address', 'email_2'],
		['Schedule', ''],
		['Arrival date', ''],
	])
	const original = await api(page.request, 'GET', `/forms/${source.form.id}`)
	expect(original.questions.map(({ text }) => text)).toEqual([
		'Your e-mail address',
	])
})

test('Copying a question to the only other form names it and its one section', async ({
	page,
}) => {
	const source = await createForm(page, 'Team offsite', [
		['short', 'Your e-mail address'],
	])
	const target = await createForm(page, 'Spring offsite', [
		['section', 'About you'],
		['short', 'Your name'],
	])
	await page.goto(`apps/forms/${source.form.hash}/edit`)

	await page
		.getByRole('listitem', { name: 'Question number 1' })
		.getByRole('button', { name: 'Actions', exact: true })
		.click()
	await page.getByRole('button', { name: 'Copy to another form' }).click()
	const dialog = page.getByRole('dialog', { name: 'Copy to another form' })
	const copy = dialog.getByRole('button', { name: 'Copy' })
	await expect(copy).toBeEnabled()
	await expect(dialog.getByText('Spring offsite', { exact: true })).toBeVisible()
	await expect(dialog.getByText('About you', { exact: true })).toBeVisible()
	await expect(dialog.getByRole('combobox')).toHaveCount(0)
	await expect(copy).toHaveAccessibleDescription(
		'Copy to Spring offsite Paste into About you',
	)
	await copy.click()
	await expect(dialog).toHaveCount(0)

	const { questions } = await api(page.request, 'GET', `/forms/${target.form.id}`)
	expect(questions.map(({ text }) => text)).toEqual([
		'About you',
		'Your name',
		'Your e-mail address',
	])
})

test('Copying a question to a form that refuses it says why and keeps the dialog open', async ({
	page,
}) => {
	const source = await createForm(page, 'Team offsite', [
		['short', 'Your e-mail address'],
	])
	await createForm(page, 'Spring offsite', [])
	await page.route('**/questions/copy', (route) =>
		route.fulfill({
			status: 403,
			contentType: 'application/json',
			body: JSON.stringify({
				ocs: {
					meta: {
						status: 'failure',
						statuscode: 403,
						message: 'Form is currently locked by another user.',
					},
					data: [],
				},
			}),
		}),
	)
	await page.goto(`apps/forms/${source.form.hash}/edit`)

	await page
		.getByRole('listitem', { name: 'Question number 1' })
		.getByRole('button', { name: 'Actions', exact: true })
		.click()
	await page.getByRole('button', { name: 'Copy to another form' }).click()
	const dialog = page.getByRole('dialog', { name: 'Copy to another form' })
	await expect(dialog.getByText('Spring offsite', { exact: true })).toBeVisible()
	await dialog.getByRole('button', { name: 'Copy' }).click()

	await expect(
		page.getByText(
			'Could not copy the question, because that form is locked or archived.',
		),
	).toBeVisible()
	await expect(dialog).toHaveCount(1)
	await expect(dialog.getByRole('button', { name: 'Copy' })).toBeEnabled()
})

test('Copying a question to another form without another form says there is nothing to copy to', async ({
	page,
}) => {
	const source = await createForm(page, 'Team offsite', [
		['short', 'Your e-mail address'],
	])
	await page.goto(`apps/forms/${source.form.hash}/edit`)

	await page
		.getByRole('listitem', { name: 'Question number 1' })
		.getByRole('button', { name: 'Actions', exact: true })
		.click()
	await page.getByRole('button', { name: 'Copy to another form' }).click()

	await expect(
		page
			.getByRole('dialog', { name: 'Copy to another form' })
			.getByText('No other forms to copy to'),
	).toBeVisible()
})

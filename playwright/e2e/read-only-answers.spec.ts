/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Browser, Page } from '@playwright/test'
import type { FormsOption, FormsQuestion } from '../../src/types/Entities.d.ts'

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { addQuestion, api } from '../support/helpers.ts'
import { SubmitSection } from '../support/sections/SubmitSection.ts'

const test = mergeTests(randomUserTest, submitTest)

type Question = FormsQuestion & { options: FormsOption[] }

/**
 * The id of an option
 *
 * @param question the question
 * @param text the text of the option
 */
function optionId(question: Question, text: string): string {
	return String(question.options.find((option) => option.text === text)!.id)
}

/**
 * Create a link share with read-only answers
 *
 * @param request the request context of the owner
 * @param formId the id of the form
 * @param readOnlyAnswers the answers by question id
 */
function addLink(
	request: APIRequestContext,
	formId: number,
	readOnlyAnswers?: Record<number, unknown>,
) {
	return api(request, 'POST', `/forms/${formId}/shares`, {
		shareType: 3,
		permissions: ['submit', 'embed'],
		readOnlyAnswers,
	})
}

/**
 * Open a page without a session
 *
 * @param browser the browser
 * @param baseURL the address of the server
 * @param url the address of the page
 */
async function visit(browser: Browser, baseURL: string | undefined, url: string) {
	const page = await browser.newPage({ storageState: undefined, baseURL })
	await page.goto(url)
	return { page, submitView: new SubmitSection(page) }
}

/**
 * The stored answers of the latest submission by question id
 *
 * @param request the request context of the owner
 * @param formId the id of the form
 */
async function getStoredAnswers(request: APIRequestContext, formId: number) {
	const { submissions } = await api(request, 'GET', `/forms/${formId}/submissions`)
	const latest = submissions.reduce((a: { id: number }, b: { id: number }) =>
		a.id > b.id ? a : b,
	)
	const answers: Record<number, string[]> = {}
	for (const { questionId, text } of latest.answers) {
		answers[questionId] = [...(answers[questionId] ?? []), text]
	}
	return answers
}

/**
 * Open the view that builds a link
 *
 * @param page the page of the owner
 * @param hash the hash of the form
 * @param shareId the id of the share
 */
async function openPrefill(page: Page, hash: string, shareId: number) {
	await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
	await page.goto(`apps/forms/${hash}/prefill?share=${shareId}`)
	return page.getByRole('button', { name: 'Copy pre-filled link' })
}

for (const view of ['s', 'embed']) {
	test(`Read-only answers of every type cannot be changed on /${view}/`, async ({
		page,
		browser,
		baseURL,
	}) => {
		const form = await api(page.request, 'POST', '/forms')
		const add = (
			type: string,
			text: string,
			properties: Record<string, unknown> = {},
			options: Record<string, string[]> = {},
		) => addQuestion(page.request, form.id, type, text, properties, options)
		const abc = { choice: ['A', 'B', 'C'] }
		const cells = { row: ['Row 1', 'Row 2'], column: ['Left', 'Right'] }

		const short = await add('short', 'Short')
		const long = await add('long', 'Long')
		const dropdown = await add('dropdown', 'Dropdown', {}, abc)
		const date = await add('date', 'Date')
		const time = await add('time', 'Time')
		const color = await add('color', 'Color')
		const radio = await add('multiple_unique', 'Radio', {}, abc)
		const boxes = await add(
			'multiple',
			'Boxes',
			{
				extraSettings: {
					allowOtherAnswer: true,
					optionsLimitMax: 2,
					lengthMax: 20,
				},
			},
			abc,
		)
		const scale = await add('linearscale', 'Scale')
		const ranking = await add(
			'ranking',
			'Ranking',
			{ description: 'Order of importance' },
			abc,
		)
		const grid = await add('grid', 'Grid', { subtype: 'radio' }, cells)
		const numbers = await add('grid', 'Numbers', { subtype: 'number' }, cells)
		const comment = await add('short', 'Comment')
		const order = ['C', 'A', 'B']
		const share = await addLink(page.request, form.id, {
			[short.id]: ['Fixed'],
			[long.id]: ['Two\nlines'],
			[dropdown.id]: [optionId(dropdown, 'B')],
			[date.id]: ['2026-12-24'],
			[time.id]: ['14:30'],
			[color.id]: ['#0082c9'],
			[radio.id]: [optionId(radio, 'B')],
			[boxes.id]: [optionId(boxes, 'A'), 'system-other-answer:D'],
			[scale.id]: ['4'],
			[ranking.id]: order.map((text) => optionId(ranking, text)),
			[grid.id]: { [optionId(grid, 'Row 1')]: optionId(grid, 'Right') },
			[numbers.id]: {
				[optionId(numbers, 'Row 1')]: { [optionId(numbers, 'Left')]: '7' },
			},
		})

		const { page: visitor, submitView } = await visit(
			browser,
			baseURL,
			`apps/forms/${view}/${share.shareWith}#${short.correlationId}=URL&${comment.correlationId}=Hello`,
		)
		const question = (name: string) => submitView.getQuestion(name)
		for (const [name, value] of [
			['Short', 'Fixed'],
			['Long', 'Two\nlines'],
			['Dropdown', 'B'],
			['Date', /2026/],
			['Time', /30/],
			['Color', '#0082c9'],
		] as const) {
			const field = question(name).getByRole('textbox')
			await expect(field).toHaveValue(value)
			await expect(field).not.toBeEditable()
			await expect(
				question(name).getByRole('img', { name: 'Read-only' }),
			).toBeVisible()
		}
		for (const [name, role, checked] of [
			['Radio', 'radio', 1],
			['Boxes', 'checkbox', 2],
			['Scale', 'radio', 1],
			['Grid', 'radio', 1],
		] as const) {
			const inputs = question(name).getByRole(role, { includeHidden: true })
			const enabled = inputs.and(visitor.locator(':enabled'))
			await expect(inputs.and(visitor.locator(':checked'))).toHaveCount(
				checked,
			)
			await expect(enabled).toHaveCount(0)
		}
		await expect(question('Boxes').getByRole('textbox')).not.toBeEditable()
		await expect(question('Boxes').getByText('Choose at most')).toHaveCount(0)
		expect(
			await visitor
				.locator('form [aria-describedby]')
				.evaluateAll((elements) =>
					elements
						.flatMap((element) =>
							element.getAttribute('aria-describedby')!.split(' '),
						)
						.filter((id) => !document.getElementById(id)),
				),
		).toEqual([])
		await expect(question('Short').getByRole('textbox')).toHaveAccessibleName(
			'Read-only Short',
		)
		await expect(
			question('Ranking').getByRole('list').getByRole('listitem'),
		).toHaveText(order.map((text, index) => `${index + 1}. ${text}`))
		await expect(
			question('Ranking').getByRole('list'),
		).toHaveAccessibleDescription(/Order of importance/)
		await expect(
			question('Numbers').getByRole('spinbutton').first(),
		).toHaveValue('7')
		await expect(
			question('Numbers').getByRole('spinbutton').first(),
		).not.toBeEditable()

		await expect(question('Comment').getByRole('textbox')).toHaveValue('Hello')
		await submitView.clearForm()
		await expect(question('Short').getByRole('textbox')).toHaveValue('Fixed')
		await submitView.fillText('Comment', 'Mine')
		await visitor.route('**/submissions', async (route) => {
			const data = route.request().postDataJSON()
			data.answers[short.id] = ['Changed']
			delete data.answers[radio.id]
			await route.continue({ postData: JSON.stringify(data) })
		})
		expect((await submitView.submit()).ok()).toBe(true)
		const stored = await getStoredAnswers(page.request, form.id)
		expect(stored[short.id]).toEqual(['Fixed'])
		expect(stored[radio.id]).toEqual(['B'])
		expect(stored[comment.id]).toEqual(['Mine'])
		await visitor.close()
	})
}

test('Hidden and read-only can be combined, and jumps follow the read-only answer', async ({
	page,
	browser,
	baseURL,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const course = await addQuestion(
		page.request,
		form.id,
		'multiple_unique',
		'Course',
		{ isRequired: true, extraSettings: { hidden: true } },
		{ choice: ['One', 'Two'] },
	)
	const skipped = await addQuestion(page.request, form.id, 'short', 'Skipped')
	const comment = await addQuestion(page.request, form.id, 'short', 'Comment')
	const option = (text: string) =>
		course.options.find((option) => option.text === text)!
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${course.id}`, {
		keyValuePairs: {
			extraSettings: {
				hidden: true,
				goTo: [
					{
						option: option('Two').correlationId,
						target: comment.correlationId,
					},
				],
			},
		},
	})
	const share = await addLink(page.request, form.id, {
		[course.id]: [String(option('Two').id)],
	})
	const other = await addLink(page.request, form.id)

	const { page: visitor, submitView } = await visit(
		browser,
		baseURL,
		`apps/forms/s/${share.shareWith}#${course.correlationId}=${option('One').correlationId}`,
	)
	await expect(submitView.getQuestion('Comment')).toBeVisible()
	await expect(submitView.getQuestion('Course')).toHaveCount(0)
	await expect(submitView.getQuestion('Skipped')).toHaveCount(0)
	await submitView.fillText('Comment', 'Hi')
	expect((await submitView.submit()).ok()).toBe(true)
	expect(await getStoredAnswers(page.request, form.id)).toEqual({
		[course.id]: ['Two'],
		[comment.id]: ['Hi'],
	})

	await visitor.goto(
		`apps/forms/s/${other.shareWith}#${course.correlationId}=${option('One').correlationId}`,
	)
	await submitView.fillText('Skipped', 'Not skipped')
	expect((await submitView.submit()).ok()).toBe(true)
	expect(await getStoredAnswers(page.request, form.id)).toEqual({
		[course.id]: ['One'],
		[skipped.id]: ['Not skipped'],
	})
	await visitor.close()
})

test('An answer is set to read-only when building a link', async ({
	page,
	browser,
	baseURL,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const customer = await addQuestion(page.request, form.id, 'short', 'Customer')
	const comment = await addQuestion(page.request, form.id, 'short', 'Comment')
	const share = await addLink(page.request, form.id)
	const copy = await openPrefill(page, form.hash, share.id)
	const readOnly = page.getByRole('switch', { name: 'Read-only: Customer' })
	const getShares = async () =>
		(await api(page.request, 'GET', `/forms/${form.id}`)).shares
	const getLink = () => page.evaluate(() => navigator.clipboard.readText())

	await expect(readOnly).toBeDisabled()
	await expect(readOnly).toHaveAccessibleDescription('Enter a valid answer first')
	await submitView.getQuestion('Customer').getByRole('textbox').press('Enter')
	await expect(
		submitView.getQuestion('Comment').getByRole('textbox'),
	).toBeFocused()
	await submitView.fillText('Customer', 'C-42')
	await expect(readOnly).toHaveAccessibleDescription('')
	await submitView.fillText('Comment', 'Hello')
	await readOnly.focus()
	await page.keyboard.press('Space')
	await expect(readOnly).toBeChecked()

	await submitView.fillText('Customer', '')
	await expect(
		submitView
			.getQuestion('Customer')
			.getByText('Enter an answer or turn off read-only.'),
	).toBeVisible()
	await copy.click()
	await expect(page.getByText('Enter a valid answer for "Customer"')).toBeVisible()
	expect((await getShares())[0].readOnlyAnswers).toBeNull()

	await submitView.fillText('Customer', 'C-42')
	await copy.click()
	await expect(page.getByText('Form link copied', { exact: true })).toBeVisible()
	expect((await getShares())[0].readOnlyAnswers).toEqual({
		[customer.id]: ['C-42'],
	})
	const link = await getLink()
	expect(link).toContain(`${comment.correlationId}=Hello`)
	expect(link).not.toContain('C-42')

	const { page: visitor, submitView: visitorView } = await visit(
		browser,
		baseURL,
		link,
	)
	await expect(
		visitorView.getQuestion('Customer').getByRole('textbox'),
	).toHaveValue('C-42')
	await visitor.close()

	await page.reload()
	await expect(readOnly).toBeChecked()
	await submitView.fillText('Customer', 'C-43')
	await copy.click()
	const dialog = page.getByRole('dialog', { name: 'Change read-only answers' })
	await dialog.getByRole('button', { name: 'Create a new link' }).click()
	await expect.poll(async () => (await getShares()).length).toBe(2)
	const [first, second] = await getShares()
	expect(first.readOnlyAnswers).toEqual({ [customer.id]: ['C-42'] })
	expect(second.readOnlyAnswers).toEqual({ [customer.id]: ['C-43'] })
	expect(second.permissions).toEqual(first.permissions)
	await expect(page).toHaveURL(new RegExp(`share=${second.id}$`))
	expect(await getLink()).toContain(second.shareWith)

	await submitView.fillText('Customer', 'C-44')
	await expect(async () => {
		await copy.click()
		await expect(dialog).toBeVisible({ timeout: 1000 })
	}).toPass()
	await dialog.getByRole('button', { name: 'Change this link' }).click()
	await expect
		.poll(async () => (await getShares())[1].readOnlyAnswers)
		.toEqual({ [customer.id]: ['C-44'] })
	expect(await getShares()).toHaveLength(2)

	await page.goto(`apps/forms/${form.hash}/prefill`)
	await expect(copy).toBeVisible()
	await expect(page.getByRole('switch')).toHaveCount(0)
})

test('Deleting an option of a read-only answer closes the link', async ({
	page,
	browser,
	baseURL,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const course = await addQuestion(
		page.request,
		form.id,
		'dropdown',
		'Course',
		{},
		{ choice: ['One', 'Two'] },
	)
	const share = await addLink(page.request, form.id, {
		[course.id]: [optionId(course, 'Two')],
	})
	await page.goto(`apps/forms/${form.hash}/edit`)
	const question = page.getByRole('listitem', { name: 'Question number 1' })
	await expect(
		question.getByText('1 link has a read-only answer for this question.'),
	).toBeVisible()
	await page.getByRole('button', { name: 'Share', exact: true }).click()
	await expect(page.getByText('1 read-only answer', { exact: true })).toBeVisible()

	await question.getByRole('button', { name: 'Delete answer' }).last().click()
	await expect(page.getByText(/^1 link takes no more responses/)).toBeVisible()
	const warning = page.getByText('Link closed. Update read-only answers')
	await expect(warning).toContainText('Course')
	await page.reload()
	await page.getByRole('button', { name: 'Share', exact: true }).click()
	await expect(warning).toContainText('Course')

	const { page: visitor } = await visit(
		browser,
		baseURL,
		`apps/forms/s/${share.shareWith}`,
	)
	await expect(
		visitor.getByText('Form not available through this link'),
	).toBeVisible()
	await visitor.close()

	await question.getByRole('button', { name: 'Actions', exact: true }).click()
	await page.getByRole('button', { name: 'Delete question' }).click()
	await expect(question).toHaveCount(0)
	await expect(warning).toHaveCount(0)
	await expect(page.getByText('1 read-only answer', { exact: true })).toHaveCount(
		0,
	)
})

test('Limiting an answer below a read-only one warns until it fits again', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const priority = await addQuestion(
		page.request,
		form.id,
		'ranking',
		'Priority',
		{},
		{ choice: ['One', 'Two'] },
	)
	await addLink(page.request, form.id, {
		[priority.id]: [optionId(priority, 'Two'), optionId(priority, 'One')],
	})
	await page.goto(`apps/forms/${form.hash}/edit`)
	await page.getByRole('button', { name: 'Share', exact: true }).click()
	const closed = page.getByText('Link closed. Update read-only answers')
	await expect(page.getByText('1 read-only answer', { exact: true })).toBeVisible()

	const question = page.getByRole('listitem', { name: 'Question number 1' })
	const newAnswer = question.getByRole('textbox', { name: 'Add a new answer' })
	await newAnswer.fill('Three')
	await newAnswer.press('Enter')
	await expect(page.getByText(/^1 link takes no more responses/)).toBeVisible()
	await expect(closed).toContainText('Priority')

	await question.getByRole('button', { name: 'Delete answer' }).last().click()
	await expect(closed).toHaveCount(0)
})

test('A closed link opens again when its question lost its title', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const customer = await addQuestion(page.request, form.id, 'short', 'Customer')
	await addQuestion(page.request, form.id, 'short', 'Comment')
	const share = await addLink(page.request, form.id, { [customer.id]: ['C-42'] })
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${customer.id}`, {
		keyValuePairs: { text: '' },
	})
	const copy = await openPrefill(page, form.hash, share.id)
	await copy.click()
	await expect
		.poll(
			async () =>
				(await api(page.request, 'GET', `/forms/${form.id}`)).shares[0]
					.readOnlyAnswers,
		)
		.toBeNull()
})

test('Read-only answers of skipped questions are kept', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const choice = await addQuestion(
		page.request,
		form.id,
		'dropdown',
		'Choice',
		{},
		{ choice: ['Yes', 'No'] },
	)
	const customer = await addQuestion(page.request, form.id, 'short', 'Customer')
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${choice.id}`, {
		keyValuePairs: {
			extraSettings: {
				goTo: [
					{
						option: choice.options.find(({ text }) => text === 'No')!
							.correlationId,
						target: 'submit',
					},
				],
			},
		},
	})
	const stored = {
		[choice.id]: [optionId(choice, 'No')],
		[customer.id]: ['C-42'],
	}
	const share = await addLink(page.request, form.id, stored)
	const copy = await openPrefill(page, form.hash, share.id)
	await expect(submitView.getQuestion('Choice')).toBeVisible()
	await copy.click()
	await expect(page.getByText('Form link copied', { exact: true })).toBeVisible()
	await expect(page.getByRole('dialog')).toHaveCount(0)
	const { shares } = await api(page.request, 'GET', `/forms/${form.id}`)
	expect(shares[0].readOnlyAnswers).toEqual(stored)
})

test('Another link starts without the read-only answers of the first one', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const customer = await addQuestion(page.request, form.id, 'short', 'Customer')
	const first = await addLink(page.request, form.id, { [customer.id]: ['C-42'] })
	const second = await addLink(page.request, form.id)
	const answer = submitView.getQuestion('Customer').getByRole('textbox')
	await openPrefill(page, form.hash, first.id)
	await expect(answer).toHaveValue('C-42')
	await page.getByRole('button', { name: 'Share', exact: true }).click()
	await page
		.locator('.share-div--link')
		.nth(1)
		.getByRole('button', { name: 'Actions' })
		.click()
	await page.getByRole('menuitem', { name: /re-fill/ }).click()
	await expect(page).toHaveURL(new RegExp(`share=${second.id}$`))
	await expect(answer).toHaveValue('')
	await expect(
		page.getByRole('switch', { name: 'Read-only: Customer' }),
	).not.toBeChecked()
})

test('The owner can repair a closed link whose question is skipped by a jump', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const course = await addQuestion(
		page.request,
		form.id,
		'multiple_unique',
		'Course',
		{},
		{ choice: ['One', 'Two'] },
	)
	const code = await addQuestion(page.request, form.id, 'short', 'Code')
	const share = await addLink(page.request, form.id, { [code.id]: ['47110'] })
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${course.id}`, {
		keyValuePairs: {
			extraSettings: {
				goTo: [
					{
						option: course.options.find(
							(option: FormsOption) => option.text === 'One',
						).correlationId,
						target: 'submit',
					},
				],
			},
		},
	})
	const copy = await openPrefill(page, form.hash, share.id)
	await expect(submitView.getQuestion('Course')).toBeVisible()
	await expect(submitView.getQuestion('Code')).toHaveCount(0)

	const option = (text: string) =>
		submitView
			.getQuestion('Course')
			.getByRole('radio', { name: text })
			.check({ force: true })
	await option('Two')
	await submitView.fillText('Code', '')
	await option('One')
	await expect(submitView.getQuestion('Code')).toHaveCount(0)
	await copy.click()
	await expect(submitView.getQuestion('Code')).toBeVisible()

	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${code.id}`, {
		keyValuePairs: { extraSettings: { lengthMax: 4 } },
	})
	await page.reload()
	await expect(submitView.getQuestion('Code')).toBeVisible()
	await page
		.getByRole('toolbar', { name: 'View mode' })
		.getByText('View', { exact: true })
		.click()
	await expect(copy).toHaveCount(0)
	await expect(submitView.getQuestion('Course')).toBeVisible()
	await expect(submitView.getQuestion('Code')).toHaveCount(0)
	await page.goBack()
	await submitView.fillText('Code', '4711')
	await copy.click()
	await page
		.getByRole('dialog', { name: 'Change read-only answers' })
		.getByRole('button', { name: 'Change this link' })
		.click()
	await expect
		.poll(
			async () =>
				(await api(page.request, 'GET', `/forms/${form.id}`)).shares[0],
		)
		.toMatchObject({
			readOnlyAnswers: { [code.id]: ['4711'] },
			invalidReadOnlyAnswers: [],
		})
})

test('An answer "Other" without a text cannot be read-only', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(
		page.request,
		form.id,
		'multiple',
		'Topics',
		{ extraSettings: { allowOtherAnswer: true } },
		{ choice: ['A'] },
	)
	const share = await addLink(page.request, form.id)
	await openPrefill(page, form.hash, share.id)
	const topics = submitView.getQuestion('Topics')
	const readOnly = page.getByRole('switch', { name: 'Read-only: Topics' })

	await topics
		.getByRole('checkbox', { name: 'A', exact: true })
		.check({ force: true })
	await expect(readOnly).toBeEnabled()
	await topics.getByRole('checkbox', { name: /^Other/ }).check({ force: true })
	await expect(readOnly).toBeDisabled()
})

test('Opening another form while a new link is saved leaves that form alone', async ({
	page,
	submitView,
}) => {
	const [form, other] = [
		await api(page.request, 'POST', '/forms'),
		await api(page.request, 'POST', '/forms'),
	]
	await api(page.request, 'PATCH', `/forms/${other.id}`, {
		keyValuePairs: { title: 'Other form' },
	})
	const name = await addQuestion(page.request, form.id, 'short', 'Name')
	const share = await addLink(page.request, form.id, { [name.id]: ['Alice'] })
	const copy = await openPrefill(page, form.hash, share.id)
	await submitView.fillText('Name', 'Bob')
	await copy.click()

	let release = () => {}
	const held = new Promise<void>((resolve) => {
		release = resolve
	})
	await page.route(/\/shares$/, async (route) => {
		await held
		await route.continue()
	})
	await page
		.getByRole('dialog', { name: 'Change read-only answers' })
		.getByRole('button', { name: 'Create a new link' })
		.click()
	await page.getByRole('link', { name: 'Other form' }).click()
	await expect(page).toHaveURL(new RegExp(other.hash))
	const saved = page.waitForResponse(/\/shares$/)
	release()
	expect((await saved).ok()).toBe(true)
	await expect
		.poll(
			async () =>
				(await api(page.request, 'GET', `/forms/${form.id}`)).shares.length,
		)
		.toBe(2)
	await expect(page).not.toHaveURL(/share=/)
	await expect(page.getByText('Form link copied', { exact: true })).toHaveCount(0)
})

test('Read-only answers of an archived form cannot be changed', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const customer = await addQuestion(page.request, form.id, 'short', 'Customer')
	const share = await addLink(page.request, form.id, { [customer.id]: ['C-42'] })
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${customer.id}`, {
		keyValuePairs: { extraSettings: { lengthMax: 2 } },
	})
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { state: 2 },
	})
	const copy = await openPrefill(page, form.hash, share.id)
	await expect(
		submitView.getQuestion('Customer').getByRole('textbox'),
	).not.toBeEditable()
	await expect(
		submitView.getQuestion('Customer').getByRole('textbox'),
	).toHaveAccessibleDescription(/not valid anymore/)
	await expect(page.getByRole('switch')).toHaveCount(0)
	await copy.click()
	await expect(
		page.getByText('The read-only answer to "Customer" is not valid anymore'),
	).toBeVisible()
})

test('An editor who does not own the form cannot change read-only answers', async ({
	page,
	browser,
	baseURL,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const customer = await addQuestion(page.request, form.id, 'short', 'Customer')
	const share = await addLink(page.request, form.id, { [customer.id]: ['C-42'] })
	const user = await createRandomUser()
	await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 0,
		shareWith: user.userId,
		permissions: ['edit', 'submit'],
	})
	const editor = await browser.newPage({ storageState: undefined, baseURL })
	await login(editor.request, user)
	const copy = await openPrefill(editor, form.hash, share.id)
	const answer = new SubmitSection(editor)
		.getQuestion('Customer')
		.getByRole('textbox')
	await expect(answer).toHaveValue('C-42')
	await expect(answer).not.toBeEditable()
	await expect(editor.getByRole('switch')).toHaveCount(0)
	await expect(editor.getByRole('button', { name: 'Clear form' })).toBeDisabled()
	await copy.click()
	await expect(editor.getByText('Form link copied', { exact: true })).toBeVisible()
	await editor.close()
})

test('An editor cannot copy a link with a partly invalid read-only answer', async ({
	page,
	browser,
	baseURL,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const topics = await addQuestion(
		page.request,
		form.id,
		'multiple',
		'Topics',
		{},
		{ choice: ['A', 'B'] },
	)
	const share = await addLink(page.request, form.id, {
		[topics.id]: [optionId(topics, 'A'), optionId(topics, 'B')],
	})
	const user = await createRandomUser()
	await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 0,
		shareWith: user.userId,
		permissions: ['edit', 'submit'],
	})
	await api(
		page.request,
		'DELETE',
		`/forms/${form.id}/questions/${topics.id}/options/${optionId(topics, 'B')}`,
	)
	const editor = await browser.newPage({ storageState: undefined, baseURL })
	await login(editor.request, user)
	const copy = await openPrefill(editor, form.hash, share.id)
	await copy.click()
	await expect(
		editor.getByText('The read-only answer to "Topics" is not valid anymore'),
	).toBeVisible()
	await expect(editor.getByText('Form link copied', { exact: true })).toHaveCount(
		0,
	)
	await editor.close()
})

test('An invalid read-only answer shows what is wrong with it', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(page.request, form.id, 'short', 'Name', { isRequired: true })
	const code = await addQuestion(page.request, form.id, 'short', 'Code', {
		extraSettings: { lengthMin: 4 },
	})
	const share = await addLink(page.request, form.id, { [code.id]: ['4711'] })
	const copy = await openPrefill(page, form.hash, share.id)
	await submitView.fillText('Code', '47')
	await copy.click()
	await expect(
		page.getByText('Enter a valid answer for "Code" or turn off read-only.'),
	).toBeVisible()
	const answer = submitView.getQuestion('Code').getByRole('textbox')
	await expect(answer).toBeFocused()
	await expect(answer).toHaveAccessibleDescription(/at least 4 characters/)
	await expect(
		submitView.getQuestion('Name').locator('[aria-invalid="true"]'),
	).toHaveCount(0)
})

test('A cleared read-only grid asks for an answer', async ({ page, submitView }) => {
	const form = await api(page.request, 'POST', '/forms')
	const grid = await addQuestion(
		page.request,
		form.id,
		'grid',
		'Numbers',
		{ subtype: 'number' },
		{ row: ['Row 1'], column: ['Left'] },
	)
	const share = await addLink(page.request, form.id, {
		[grid.id]: {
			[optionId(grid, 'Row 1')]: { [optionId(grid, 'Left')]: '7' },
		},
	})
	await openPrefill(page, form.hash, share.id)
	const question = submitView.getQuestion('Numbers')
	const error = question.getByText('Enter an answer or turn off read-only.')
	await expect(question.getByRole('spinbutton')).toHaveValue('7')
	await expect(error).toHaveCount(0)
	await question.getByRole('spinbutton').fill('')
	await expect(error).toBeVisible()
})

test('Leaving with unsaved read-only answers needs a confirmation', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const name = await addQuestion(page.request, form.id, 'short', 'Name')
	const share = await addLink(page.request, form.id, { [name.id]: ['Alice'] })
	const copy = await openPrefill(page, form.hash, share.id)
	const edit = page
		.getByRole('toolbar', { name: 'View mode' })
		.getByText('Edit', { exact: true })
	const dialog = page.getByRole('dialog', { name: 'Leave form' })

	await submitView.fillText('Name', 'Bob')
	await edit.click()
	await dialog.getByRole('button', { name: 'Abort' }).click()
	await expect(copy).toBeVisible()
	await submitView.fillText('Name', 'Alice')
	await edit.click()
	await expect(page).toHaveURL(/\/edit$/)
	await expect(dialog).toHaveCount(0)
})

test('Creating a new link twice saves it once', async ({ page, submitView }) => {
	const form = await api(page.request, 'POST', '/forms')
	const name = await addQuestion(page.request, form.id, 'short', 'Name')
	const share = await addLink(page.request, form.id, { [name.id]: ['Alice'] })
	const copy = await openPrefill(page, form.hash, share.id)
	await submitView.fillText('Name', 'Bob')

	let release = () => {}
	const held = new Promise<void>((resolve) => {
		release = resolve
	})
	await page.route(/\/shares$/, async (route) => {
		await held
		await route.continue()
	})
	const create = page
		.getByRole('dialog', { name: 'Change read-only answers' })
		.getByRole('button', { name: 'Create a new link' })
	await copy.click()
	await create.click()
	await expect(create).toHaveCount(0)
	await expect(copy).toBeDisabled()
	await copy.click({ force: true })
	await expect(create).toHaveCount(0)
	release()
	await expect(page).not.toHaveURL(new RegExp(`share=${share.id}$`))
	const { shares } = await api(page.request, 'GET', `/forms/${form.id}`)
	expect(shares).toHaveLength(2)
})

test('An outdated check of the links does not replace a newer one', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const code = await addQuestion(page.request, form.id, 'short', 'Code')
	await addLink(page.request, form.id, { [code.id]: ['C-42'] })
	await page.goto(`apps/forms/${form.hash}/edit`)
	await page.getByRole('button', { name: 'Share', exact: true }).click()
	await expect(page.getByText('1 read-only answer', { exact: true })).toBeVisible()
	const title = page
		.getByRole('listitem', { name: 'Question number 1' })
		.getByRole('textbox', { name: /^Title of/ })

	let release = () => {}
	const held = new Promise<void>((resolve) => {
		release = resolve
	})
	let checks = 0
	await page.route(new RegExp(`/forms/${form.id}$`), async (route) => {
		if (route.request().method() !== 'GET') {
			await route.continue()
			return
		}
		const response = await route.fetch()
		const isFirst = ++checks === 1
		if (isFirst) {
			await held
		}
		const body = await response.json()
		if (isFirst) {
			body.ocs.data.shares[0].invalidReadOnlyAnswers = [code.id]
		}
		await route.fulfill({ response, json: body })
	})
	await title.fill('Code 1')
	await expect.poll(() => checks).toBe(1)
	await title.fill('Code 2')
	await expect.poll(() => checks).toBe(2)
	const first = page.waitForResponse(new RegExp(`/forms/${form.id}$`))
	release()
	await first
	await expect(page.getByText(/^1 link takes no more responses/)).toHaveCount(0)
	await expect(
		page.getByText('Link closed. Update read-only answers'),
	).toHaveCount(0)
})

/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Browser, Page } from '@playwright/test'
import type { FormsOption, FormsQuestion } from '../../src/types/Entities.d.ts'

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
	const answers: Record<number, string[]> = {}
	for (const { questionId, text } of submissions[0].answers) {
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
			{ extraSettings: { allowOtherAnswer: true } },
			abc,
		)
		const scale = await add('linearscale', 'Scale')
		const ranking = await add('ranking', 'Ranking', {}, abc)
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
		await expect(
			question('Ranking').getByRole('list').getByRole('listitem'),
		).toHaveText(order.map((text, index) => `${index + 1}. ${text}`))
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
	await expect(
		submitView.getQuestion('Customer').getByText('Enter an answer first'),
	).toBeVisible()
	await submitView.fillText('Customer', 'C-42')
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
	await expect(page.getByText('Enter an answer for "Customer"')).toBeVisible()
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
	await expect(
		page.getByText(/^1 link has a read-only answer with this option/),
	).toBeVisible()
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
})

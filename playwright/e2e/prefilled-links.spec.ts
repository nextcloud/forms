/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext } from '@playwright/test'
import type { FormsOption, FormsQuestion } from '../../src/types/Entities.d.ts'

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { api } from '../support/helpers.ts'
import { SubmitSection } from '../support/sections/SubmitSection.ts'

const test = mergeTests(randomUserTest, submitTest)

const INTERNAL_LINK_HINT =
	'The internal link only fills in the answers for people who are already logged in.'

/**
 * Add a question to a form
 *
 * @param request the request context of the page
 * @param formId the id of the form
 * @param type the question type
 * @param text the title
 * @param properties further properties of the question, and the `subtype` to create it with
 * @param options the texts of the options by option type
 */
async function addQuestion(
	request: APIRequestContext,
	formId: number,
	type: string,
	text: string,
	properties: Record<string, unknown> = {},
	options: Record<string, string[]> = {},
): Promise<FormsQuestion & { options: FormsOption[] }> {
	const path = `/forms/${formId}/questions`
	const { subtype, ...keyValuePairs } = properties
	const question = await api(request, 'POST', path, { type, subtype, text })
	if (Object.keys(keyValuePairs).length > 0) {
		await api(request, 'PATCH', `${path}/${question.id}`, {
			keyValuePairs,
		})
	}
	for (const [optionType, optionTexts] of Object.entries(options)) {
		await api(request, 'POST', `${path}/${question.id}/options`, {
			optionType,
			optionTexts,
		})
	}
	return api(request, 'GET', `${path}/${question.id}`)
}

/**
 * The correlation ID of an option
 *
 * @param question the question
 * @param text the text of the option
 */
function optionKey(question: { options: FormsOption[] }, text: string): string {
	return question.options.find((option) => option.text === text)!.correlationId
}

/**
 * The parameter of a grid row by correlation IDs
 *
 * @param question the grid question
 * @param text the text of the row
 */
function rowKey(
	question: { correlationId: string; options: FormsOption[] },
	text: string,
): string {
	return `${question.correlationId}.${optionKey(question, text)}`
}

for (const view of ['s', 'embed'] as const) {
	test(`A link pre-fills every question type on /${view}/`, async ({
		page,
		browser,
		baseURL,
	}) => {
		const form = await api(page.request, 'POST', '/forms')
		const add = (...args: [string, string, object?, object?]) =>
			addQuestion(
				page.request,
				form.id,
				args[0],
				args[1],
				args[2] as Record<string, unknown>,
				args[3] as Record<string, string[]>,
			)
		const abc = { choice: ['A', 'B', 'C'] }
		const cells = { row: ['Row 1', 'Row 2'], column: ['Left', 'Right'] }

		const name = await add('short', 'Name', { name: 'full_name' })
		const amount = await add('short', 'Amount', {
			extraSettings: { validationType: 'number' },
		})
		const story = await add('long', 'Story')
		const radio = await add('multiple_unique', 'Radio', {}, abc)
		const boxes = await add(
			'multiple',
			'Boxes',
			{ extraSettings: { allowOtherAnswer: true } },
			abc,
		)
		const dropdown = await add('dropdown', 'Dropdown', {}, abc)
		const ranking = await add('ranking', 'Ranking', {}, abc)
		const scale = await add('linearscale', 'Scale')
		const date = await add('date', 'Day')
		const range = await add('date', 'Days', {
			extraSettings: { dateRange: true },
		})
		const time = await add('time', 'Clock')
		const color = await add('color', 'Color')
		const radioGrid = await add(
			'grid',
			'Radio grid',
			{ subtype: 'radio' },
			cells,
		)
		const boxGrid = await add('grid', 'Box grid', { subtype: 'checkbox' }, cells)
		const numberGrid = await add(
			'grid',
			'Number grid',
			{ subtype: 'number' },
			cells,
		)
		const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
			permissions: ['submit', 'embed'],
		})

		const params = new URLSearchParams([
			['full_name', 'Alice & Bob'],
			[amount.correlationId, '4.5'],
			[story.correlationId, 'Two\nlines'],
			[radio.correlationId, optionKey(radio, 'B')],
			[boxes.correlationId, optionKey(boxes, 'A')],
			[boxes.correlationId, optionKey(boxes, 'C')],
			[boxes.correlationId, 'other:D'],
			[dropdown.correlationId, optionKey(dropdown, 'C')],
			[ranking.correlationId, optionKey(ranking, 'C')],
			[ranking.correlationId, optionKey(ranking, 'A')],
			[ranking.correlationId, optionKey(ranking, 'B')],
			[scale.correlationId, '4'],
			[date.correlationId, '2026-12-08'],
			[range.correlationId, '2026-12-08'],
			[range.correlationId, '2026-12-10'],
			[time.correlationId, '14:30'],
			[color.correlationId, '#0082c9'],
			[rowKey(radioGrid, 'Row 1'), optionKey(radioGrid, 'Right')],
			[rowKey(boxGrid, 'Row 2'), optionKey(boxGrid, 'Left')],
			[rowKey(boxGrid, 'Row 2'), optionKey(boxGrid, 'Right')],
			[rowKey(numberGrid, 'Row 1'), `${optionKey(numberGrid, 'Left')}:7`],
		])
		const visitor = await browser.newPage({ storageState: undefined, baseURL })
		await visitor.goto(`apps/forms/${view}/${share.shareWith}#${params}`)
		const submitView = new SubmitSection(visitor)
		await expect(
			submitView.getQuestion('Name').getByRole('textbox'),
		).toHaveValue('Alice & Bob')

		const request = visitor.waitForRequest(
			(request) =>
				request.method() === 'POST'
				&& request.url().includes('/submissions'),
		)
		expect((await submitView.submit()).ok()).toBe(true)
		const optionId = (question: { options: FormsOption[] }, text: string) =>
			String(question.options.find((option) => option.text === text)!.id)
		expect((await request).postDataJSON().answers).toEqual({
			[name.id]: ['Alice & Bob'],
			[amount.id]: ['4.5'],
			[story.id]: ['Two\nlines'],
			[radio.id]: [optionId(radio, 'B')],
			[boxes.id]: [
				optionId(boxes, 'A'),
				optionId(boxes, 'C'),
				'system-other-answer:D',
			],
			[dropdown.id]: [optionId(dropdown, 'C')],
			[ranking.id]: ['C', 'A', 'B'].map((text) => optionId(ranking, text)),
			[scale.id]: ['4'],
			[date.id]: ['2026-12-08'],
			[range.id]: ['2026-12-08', '2026-12-10'],
			[time.id]: ['14:30'],
			[color.id]: ['#0082c9'],
			[radioGrid.id]: {
				[optionId(radioGrid, 'Row 1')]: optionId(radioGrid, 'Right'),
			},
			[boxGrid.id]: {
				[optionId(boxGrid, 'Row 2')]: [
					optionId(boxGrid, 'Left'),
					optionId(boxGrid, 'Right'),
				],
			},
			[numberGrid.id]: {
				[optionId(numberGrid, 'Row 1')]: {
					[optionId(numberGrid, 'Left')]: '7',
				},
			},
		})
		await visitor.close()
	})
}

test('Invalid values are skipped', async ({ page, submitView }) => {
	const form = await api(page.request, 'POST', '/forms')
	const name = await addQuestion(page.request, form.id, 'short', 'Name')
	const amount = await addQuestion(page.request, form.id, 'short', 'Amount', {
		extraSettings: { validationType: 'number' },
	})
	const huge = await addQuestion(page.request, form.id, 'short', 'Huge', {
		extraSettings: { validationType: 'number' },
	})
	const email = await addQuestion(page.request, form.id, 'short', 'Email', {
		extraSettings: { validationType: 'email' },
	})
	const phone = await addQuestion(page.request, form.id, 'short', 'Phone', {
		extraSettings: { validationType: 'phone' },
	})
	const radio = await addQuestion(
		page.request,
		form.id,
		'multiple_unique',
		'Radio',
		{},
		{ choice: ['A', 'B'] },
	)
	const scale = await addQuestion(page.request, form.id, 'linearscale', 'Scale')
	const date = await addQuestion(page.request, form.id, 'date', 'Day', {
		extraSettings: { dateMin: '2026-12-01' },
	})
	const params = new URLSearchParams([
		['unknown', 'value'],
		[name.correlationId, 'Alice'],
		[amount.correlationId, '12abc'],
		[huge.correlationId, '1e999'],
		[email.correlationId, 'alice..miller@example.org'],
		[phone.correlationId, '089,1234567'],
		[radio.correlationId, 'A'],
		[radio.correlationId, 'other:C'],
		[scale.correlationId, '9'],
		[date.correlationId, '2026-11-30'],
	])
	await page.goto(`apps/forms/${form.hash}/submit#${params}`)
	await expect(submitView.getQuestion('Name').getByRole('textbox')).toHaveValue(
		'Alice',
	)
	const request = page.waitForRequest(
		(request) =>
			request.method() === 'POST' && request.url().includes('/submissions'),
	)
	expect((await submitView.submit()).ok()).toBe(true)
	expect((await request).postDataJSON().answers).toEqual({ [name.id]: ['Alice'] })
})

test('A duplicated question gets its own technical name', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const original = await addQuestion(page.request, form.id, 'short', 'Course', {
		name: 'course_id',
	})
	const copy = await api(
		page.request,
		'POST',
		`/forms/${form.id}/questions?fromId=${original.id}&position=1`,
	)
	expect(copy.name).toBe('course_id_2')
	await page.goto(`apps/forms/${form.hash}/submit#course_id=4711&course_id_2=4712`)
	const request = page.waitForRequest(
		(request) =>
			request.method() === 'POST' && request.url().includes('/submissions'),
	)
	expect((await submitView.submit()).ok()).toBe(true)
	expect((await request).postDataJSON().answers).toEqual({
		[original.id]: ['4711'],
		[copy.id]: ['4712'],
	})
})

test('Links use the technical names of options, rows and columns', async ({
	page,
	browser,
	baseURL,
}) => {
	await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
	const form = await api(page.request, 'POST', '/forms')
	const add = async (
		type: string,
		name: string,
		options: Record<string, string[]>,
		properties: Record<string, unknown> = {},
	) => {
		const question = await addQuestion(
			page.request,
			form.id,
			type,
			name,
			{ name, ...properties },
			options,
		)
		for (const option of question.options.filter(
			({ text }) => text !== 'Unnamed',
		)) {
			await api(
				page.request,
				'PATCH',
				`/forms/${form.id}/questions/${question.id}/options/${option.id}`,
				{ keyValuePairs: { name: option.text.toLowerCase() } },
			)
		}
		return question
	}
	const choice = ['First', 'Second', 'Unnamed']
	const cells = { row: ['First', 'Unnamed'], column: ['Good', 'Bad'] }
	const first = await addQuestion(page.request, form.id, 'short', 'first', {
		name: 'first',
	})
	const radio = await add('multiple_unique', 'radio', { choice })
	const boxes = await add(
		'multiple',
		'boxes',
		{ choice },
		{ extraSettings: { allowOtherAnswer: true } },
	)
	const dropdown = await add('dropdown', 'dropdown', { choice })
	const ranking = await add('ranking', 'ranking', { choice })
	const radioGrid = await add('grid', 'marks', cells, { subtype: 'radio' })
	const boxGrid = await add('grid', 'checks', cells, { subtype: 'checkbox' })
	const numberGrid = await add('grid', 'counts', cells, {
		subtype: 'number',
	})
	const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 3,
		permissions: ['submit', 'embed'],
	})

	const named = [
		['first', 'Text'],
		['radio', 'second'],
		['boxes', 'first'],
		['boxes', optionKey(boxes, 'Unnamed')],
		['boxes', 'other:first'],
		['dropdown', 'first'],
		['ranking', 'second'],
		['ranking', optionKey(ranking, 'Unnamed')],
		['ranking', 'first'],
		['marks.first', 'good'],
		[`marks.${optionKey(radioGrid, 'Unnamed')}`, 'bad'],
		['checks.first', 'good'],
		['checks.first', 'bad'],
		['counts.first', 'bad:7'],
	]
	const id = (question: { options: FormsOption[] }, text: string) =>
		String(question.options.find((option) => option.text === text)!.id)
	const answers = {
		[first.id]: ['Text'],
		[radio.id]: [id(radio, 'Second')],
		[boxes.id]: [
			id(boxes, 'First'),
			id(boxes, 'Unnamed'),
			'system-other-answer:first',
		],
		[dropdown.id]: [id(dropdown, 'First')],
		[ranking.id]: ['Second', 'Unnamed', 'First'].map((text) =>
			id(ranking, text),
		),
		[radioGrid.id]: {
			[id(radioGrid, 'First')]: id(radioGrid, 'Good'),
			[id(radioGrid, 'Unnamed')]: id(radioGrid, 'Bad'),
		},
		[boxGrid.id]: {
			[id(boxGrid, 'First')]: [id(boxGrid, 'Good'), id(boxGrid, 'Bad')],
		},
		[numberGrid.id]: {
			[id(numberGrid, 'First')]: { [id(numberGrid, 'Bad')]: '7' },
		},
	}

	const builder = new SubmitSection(page)
	await page.goto(`apps/forms/${form.hash}/prefill`)
	await builder.fillText('first', 'Text')
	await builder.checkRadio('radio', 'Second')
	await builder.checkOption('boxes', 'First')
	await builder.checkOption('boxes', 'Unnamed')
	await builder.checkOption('boxes', 'Other')
	await builder.getQuestion('boxes').getByRole('textbox').fill('first')
	await builder.selectDropdown('dropdown', 'First')
	for (const option of ['Second', 'Unnamed', 'First']) {
		await builder.rankOption('ranking', option)
	}
	await builder.checkGridCell('marks', 'First', 'Good')
	await builder.checkGridCell('marks', 'Unnamed', 'Bad')
	await builder.checkGridCell('checks', 'First', 'Good')
	await builder.checkGridCell('checks', 'First', 'Bad')
	await (await builder.getGridCellInput('counts', 'First', 'Bad')).fill('7')
	await page.getByRole('button', { name: 'Copy pre-filled link' }).click()
	const link = await page.evaluate(() => navigator.clipboard.readText())
	const hash = new URL(link).hash
	expect([...new URLSearchParams(hash.slice(1))]).toEqual(named)

	const visitor = await browser.newPage({ storageState: undefined, baseURL })
	for (const [tab, path] of [
		[visitor, `s/${share.shareWith}`],
		[visitor, `embed/${share.shareWith}`],
		[page, form.hash],
	] as const) {
		await tab.goto('about:blank')
		await tab.goto(`apps/forms/${path}${hash}`)
		const submitView = new SubmitSection(tab)
		await expect(
			submitView.getQuestion('first').getByRole('textbox'),
		).toHaveValue('Text')
		const request = tab.waitForRequest(
			(request) =>
				request.method() === 'POST'
				&& request.url().includes('/submissions'),
		)
		expect((await submitView.submit()).ok()).toBe(true)
		expect((await request).postDataJSON().answers).toEqual(answers)
	}
	await visitor.close()
})

test('The way back from the results keeps the answers of the link', async ({
	page,
	browser,
	baseURL,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(page.request, form.id, 'short', 'Name', { name: 'who' })
	const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 3,
		permissions: ['submit', 'results_summary', 'results_responses'],
	})
	const visitor = await browser.newPage({ storageState: undefined, baseURL })
	const answer = new SubmitSection(visitor)
		.getQuestion('Name')
		.getByRole('textbox')
	const views = visitor.getByRole('navigation', { name: 'View mode' })
	await visitor.goto(`apps/forms/s/${share.shareWith}#who=Alice`)
	await expect(answer).toHaveValue('Alice')

	await views.getByRole('link', { name: 'Responses' }).click()
	await expect(visitor).toHaveURL(/#responses&who=Alice$/)
	await expect(views.getByRole('link', { name: 'Responses' })).toHaveAttribute(
		'aria-current',
		'page',
	)
	await views.getByRole('link', { name: 'Summary' }).click()
	await expect(visitor).toHaveURL(/#who=Alice$/)
	await views.getByRole('link', { name: 'Form' }).click()
	await expect(answer).toHaveValue('Alice')
	await visitor.close()
})

test('A started draft wins over the link and keeps its pre-filled answers', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const first = await addQuestion(page.request, form.id, 'short', 'First')
	const second = await addQuestion(page.request, form.id, 'short', 'Second')
	const url = (value: string) =>
		`apps/forms/${form.hash}/submit#${first.correlationId}=${value}&${second.correlationId}=${value}`
	const field = (name: string) => submitView.getQuestion(name).getByRole('textbox')
	page.on('dialog', (dialog) => void dialog.accept())

	await page.goto(url('one'))
	await expect(field('First')).toHaveValue('one')
	await field('First').fill('typed')

	await page.goto('about:blank')
	await page.goto(url('two'))
	await expect(field('First')).toHaveValue('typed')
	await expect(field('Second')).toHaveValue('one')
})

test('A draft without answers does not block the link', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const question = await addQuestion(page.request, form.id, 'short', 'Name')
	const deleted = await addQuestion(page.request, form.id, 'short', 'Deleted')
	const field = submitView.getQuestion('Name').getByRole('textbox')
	page.on('dialog', (dialog) => void dialog.accept())

	await page.goto(`apps/forms/${form.hash}/submit`)
	await field.fill('A')
	await field.fill('')
	await submitView.fillText('Deleted', 'B')
	await page.goto('about:blank')
	await api(page.request, 'DELETE', `/forms/${form.id}/questions/${deleted.id}`)
	await page.goto(`apps/forms/${form.hash}/submit#${question.correlationId}=Alice`)
	await expect(field).toHaveValue('Alice')
})

test('A draft keeps the answers given in two tabs', async ({ page, submitView }) => {
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(page.request, form.id, 'short', 'First')
	await addQuestion(page.request, form.id, 'short', 'Second')
	page.on('dialog', (dialog) => void dialog.accept())
	await page.goto(`apps/forms/${form.hash}/submit`)
	const opened = page.waitForEvent('popup')
	await page.evaluate(() => void window.open(window.location.href))
	const other = await opened
	const otherView = new SubmitSection(other)
	await expect(otherView.getQuestion('Second')).toBeVisible()

	await submitView.fillText('First', 'one')
	await otherView.fillText('Second', 'two')
	await other.close()
	await page.reload()
	await expect(submitView.getQuestion('First').getByRole('textbox')).toHaveValue(
		'one',
	)
	await expect(submitView.getQuestion('Second').getByRole('textbox')).toHaveValue(
		'two',
	)
})

test('An answer the link cannot fill in is not copied', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const email = await addQuestion(page.request, form.id, 'short', 'Email', {
		extraSettings: { validationType: 'email' },
	})
	await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
	await page.goto(`apps/forms/${form.hash}/prefill`)
	const copy = page.getByRole('button', { name: 'Copy pre-filled link' })
	const copied = page.getByText('Form link copied', { exact: true })

	await submitView.fillText('Email', 'alice@example')
	await copy.click()
	await expect(
		page.getByText('Correct or remove the answer to "Email"').last(),
	).toBeVisible()
	await expect(submitView.getQuestion('Email').getByRole('textbox')).toBeFocused()
	await expect(copied).toHaveCount(0)

	await submitView.fillText('Email', 'alice@example.org')
	await copy.click()
	await expect(copied).toBeVisible()

	await page.goto('about:blank')
	await page.goto(
		`apps/forms/${form.hash}/submit#${email.correlationId}=bob@example.org%20`,
	)
	await expect(submitView.getQuestion('Email').getByRole('textbox')).toHaveValue(
		'bob@example.org',
	)
})

test('A jump follows a pre-filled answer', async ({ page, submitView }) => {
	const form = await api(page.request, 'POST', '/forms')
	const radio = await addQuestion(
		page.request,
		form.id,
		'multiple_unique',
		'Radio',
		{},
		{ choice: ['Stay', 'Leave'] },
	)
	await addQuestion(page.request, form.id, 'short', 'Details')
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${radio.id}`, {
		keyValuePairs: {
			extraSettings: {
				goTo: [{ option: optionKey(radio, 'Leave'), target: 'submit' }],
			},
		},
	})
	const url = (text: string) =>
		`apps/forms/${form.hash}/submit#${radio.correlationId}=${optionKey(radio, text)}`

	await page.goto(url('Stay'))
	await expect(submitView.getQuestion('Details')).toBeVisible()
	await page.goto('about:blank')
	await page.goto(url('Leave'))
	await expect(submitView.getQuestion('Radio')).toBeVisible()
	await expect(submitView.getQuestion('Details')).toBeHidden()
})

test('The share menu builds a link that pre-fills the form', async ({
	page,
	browser,
	baseURL,
	submitView,
}) => {
	await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(page.request, form.id, 'short', 'Name', {
		name: 'full_name',
	})
	const radio = await addQuestion(
		page.request,
		form.id,
		'multiple_unique',
		'Radio',
		{ isRequired: true },
		{ choice: ['A', 'B'] },
	)
	const boxes = await addQuestion(
		page.request,
		form.id,
		'multiple',
		'Boxes',
		{ extraSettings: { allowOtherAnswer: true } },
		{ choice: ['A', 'B'] },
	)
	const grid = await addQuestion(
		page.request,
		form.id,
		'grid',
		'Grid',
		{ subtype: 'number' },
		{ row: ['Row 1'], column: ['Left', 'Right'] },
	)
	await addQuestion(page.request, form.id, 'file', 'Upload')
	const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 3,
	})

	await page.goto(`apps/forms/${form.hash}/edit`)
	await page.getByRole('button', { name: 'Share', exact: true }).click()
	await page
		.locator('.share-div--link')
		.getByRole('button', { name: 'Actions' })
		.click()
	await page.getByRole('menuitem', { name: 'Get pre-filled link' }).click()

	await expect(submitView.getQuestion('Name')).toBeVisible()
	await expect(submitView.getQuestion('Upload')).toBeHidden()
	await expect(submitView.submitButton).toBeHidden()
	await expect(page.getByText(INTERNAL_LINK_HINT)).toBeHidden()
	await submitView.fillText('Name', 'Alice')
	const copyButton = page.getByRole('button', { name: 'Copy pre-filled link' })
	const copied = async () => {
		await copyButton.click()
		return new URL(await page.evaluate(() => navigator.clipboard.readText()))
	}
	await expect.poll(async () => (await copied()).hash).toBe('#full_name=Alice')
	await submitView.checkRadio('Radio', 'B')
	await submitView.checkOption('Boxes', 'A')
	await submitView.checkOption('Boxes', 'Other')
	await submitView.getQuestion('Boxes').getByRole('textbox').fill('C & D')
	await (await submitView.getGridCellInput('Grid', 'Row 1', 'Right')).fill('7')
	const link = await copied()
	const params = new URLSearchParams(link.hash.slice(1))
	expect(params.getAll(boxes.correlationId)).toEqual([
		optionKey(boxes, 'A'),
		'other:C & D',
	])
	expect(params.getAll(rowKey(grid, 'Row 1'))).toEqual([
		`${optionKey(grid, 'Right')}:7`,
	])
	expect(link.search).toBe('')
	expect(link.pathname).toContain(`/s/${share.shareWith}`)
	expect(params.get(radio.correlationId)).toBe(optionKey(radio, 'B'))

	const visitor = await browser.newPage({ storageState: undefined, baseURL })
	await visitor.goto(link.href)
	const visitorView = new SubmitSection(visitor)
	await expect(visitorView.getQuestion('Name').getByRole('textbox')).toHaveValue(
		'Alice',
	)
	await expect(
		visitorView.getQuestion('Radio').getByRole('radio', { name: 'B' }),
	).toBeChecked()
	await expect(visitorView.getQuestion('Boxes').getByRole('textbox')).toHaveValue(
		'C & D',
	)
	await expect(
		await visitorView.getGridCellInput('Grid', 'Row 1', 'Right'),
	).toHaveValue('7')
	await visitor.close()

	await page.goto(`apps/forms/${form.hash}/submit`)
	await expect(submitView.getQuestion('Name').getByRole('textbox')).toHaveValue('')
})

for (const path of ['', '/submit']) {
	test(`An internal link${path && ' to the form view'} keeps special characters`, async ({
		page,
		submitView,
	}) => {
		const text = 'A & B = 100% + #1? ü %26'
		const form = await api(page.request, 'POST', '/forms')
		const name = await addQuestion(page.request, form.id, 'short', 'Name')
		const other = await addQuestion(page.request, form.id, 'short', 'Other')
		const params = new URLSearchParams([
			[name.correlationId, text],
			[other.correlationId, 'second'],
		])
		await page.goto(`apps/forms/${form.hash}${path}#${params}`)
		await expect(
			submitView.getQuestion('Name').getByRole('textbox'),
		).toHaveValue(text)
		await expect(
			submitView.getQuestion('Other').getByRole('textbox'),
		).toHaveValue('second')
	})
}

test('The view for the internal link names its limit', async ({ page }) => {
	await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(page.request, form.id, 'short', 'Name', { name: 'full_name' })

	await page.goto(`apps/forms/${form.hash}/prefill`)
	await expect(page.getByText(INTERNAL_LINK_HINT)).toBeVisible()
	await page.getByRole('textbox', { name: 'Name' }).fill('Alice')
	await page.getByRole('button', { name: 'Copy pre-filled link' }).click()
	await expect
		.poll(() => page.evaluate(() => navigator.clipboard.readText()))
		.toMatch(new RegExp(`/apps/forms/${form.hash}#full_name=Alice$`))
})

test('The top bar leads from building a link to the regular view', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(page.request, form.id, 'short', 'Name')
	const viewMode = page.getByRole('toolbar', { name: 'View mode' })
	const view = viewMode.getByRole('radio', { name: 'View' })

	await page.goto(`apps/forms/${form.hash}/prefill`)
	await page.getByRole('textbox', { name: 'Name' }).fill('Alice')
	await expect(view).toBeVisible()
	await expect(viewMode.getByRole('radio', { checked: true })).toHaveCount(0)

	await viewMode.getByText('View', { exact: true }).click()
	await expect(page).toHaveURL(new RegExp(`/${form.hash}/submit$`))
	await expect(view).toBeChecked()
	await expect(submitView.submitButton).toBeVisible()
	await expect(page.getByText(INTERNAL_LINK_HINT)).toBeHidden()
	await expect(submitView.getQuestion('Name').getByRole('textbox')).toHaveValue('')
})

test('A link has the answers of all sections on the chosen path', async ({
	page,
	submitView,
}) => {
	await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
	const form = await api(page.request, 'POST', '/forms')
	const add = (...args: [string, string, object?, object?]) =>
		addQuestion(
			page.request,
			form.id,
			...(args as [string, string, Record<string, unknown>]),
		)
	await add('section', 'Start')
	await add('short', 'Name', { name: 'full_name' })
	const path = await add('multiple_unique', 'Path', {}, { choice: ['A', 'B'] })
	const sectionA = await add('section', 'Section A', {
		extraSettings: { next: 'submit' },
	})
	await add('short', 'Details A', { name: 'details_a', isRequired: true })
	const sectionB = await add('section', 'Section B')
	await add('short', 'Details B', { name: 'details_b' })
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${path.id}`, {
		keyValuePairs: {
			extraSettings: {
				goTo: [
					{
						option: optionKey(path, 'A'),
						target: sectionA.correlationId,
					},
					{
						option: optionKey(path, 'B'),
						target: sectionB.correlationId,
					},
				],
			},
		},
	})
	const next = page.getByRole('button', { name: 'Next', exact: true })
	const back = page.getByRole('button', { name: 'Back', exact: true })
	const expectLink = (answers: Record<string, string>) =>
		expect
			.poll(async () => {
				await page
					.getByRole('button', { name: 'Copy pre-filled link' })
					.click()
				const link = await page.evaluate(() =>
					navigator.clipboard.readText(),
				)
				return Object.fromEntries(
					new URLSearchParams(new URL(link).hash.slice(1)),
				)
			})
			.toEqual(answers)
	const pathA = { [path.correlationId]: optionKey(path, 'A') }
	const pathB = { [path.correlationId]: optionKey(path, 'B') }

	await page.goto(`apps/forms/${form.hash}/prefill`)
	await submitView.fillText('Name', 'Alice')
	await submitView.checkRadio('Path', 'B')
	await next.click()
	await expect(submitView.getQuestion('Name')).toBeHidden()
	await submitView.fillText('Details B', 'Bee')
	await expect(next).toBeHidden()
	await expectLink({ full_name: 'Alice', ...pathB, details_b: 'Bee' })

	await back.click()
	await submitView.checkRadio('Path', 'A')
	await expectLink({ full_name: 'Alice', ...pathA })
	await next.click()
	await submitView.fillText('Details A', 'Aye')
	await expectLink({ full_name: 'Alice', ...pathA, details_a: 'Aye' })

	await back.click()
	await submitView.checkRadio('Path', 'B')
	await expectLink({ full_name: 'Alice', ...pathB, details_b: 'Bee' })

	const params = new URLSearchParams({ details_a: 'Aye', details_b: 'Bee' })
	await page.goto('about:blank')
	await page.goto(`apps/forms/${form.hash}#${params}`)
	for (const choice of ['A', 'B']) {
		await expect(submitView.getQuestion('Name')).toBeVisible()
		await submitView.checkRadio('Path', choice)
		await next.click()
		await expect(
			submitView.getQuestion(`Details ${choice}`).getByRole('textbox'),
		).toHaveValue(choice === 'A' ? 'Aye' : 'Bee')
		await back.click()
	}
	await next.click()
	const request = page.waitForRequest(
		(request) =>
			request.method() === 'POST' && request.url().endsWith('/submissions'),
	)
	await page.getByRole('button', { name: 'Submit', exact: true }).click()
	const submitted = Object.values((await request).postDataJSON().answers)
	expect(submitted).toContainEqual(['Bee'])
	expect(submitted).not.toContainEqual(['Aye'])
})

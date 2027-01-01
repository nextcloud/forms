/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'
import type { FormsOption, FormsQuestion } from '../../src/types/Entities.d.ts'

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { addQuestion, api, waitForApiResponse } from '../support/helpers.ts'
import { SubmitSection } from '../support/sections/SubmitSection.ts'

const test = mergeTests(randomUserTest, submitTest)

const MESSAGE = 'This form needs a personal link'

type Question = FormsQuestion & { options: FormsOption[] }

/**
 * The option of a question with a text
 *
 * @param question the question
 * @param text the text of the option
 */
function optionOf(question: Question, text: string): FormsOption {
	return question.options.find((option) => option.text === text)!
}

/**
 * Submit the form and return the submitted answers by question id
 *
 * @param page the page with the form
 */
async function submitAnswers(page: Page): Promise<Record<string, unknown>> {
	const request = page.waitForRequest(
		(request) =>
			request.method() === 'POST' && request.url().includes('/submissions'),
	)
	expect((await new SubmitSection(page).submit()).ok()).toBe(true)
	return (await request).postDataJSON().answers
}

for (const view of ['s', 'embed']) {
	test(`A hidden question takes its answer from the link (${view})`, async ({
		page,
		browser,
		baseURL,
	}) => {
		const form = await api(page.request, 'POST', '/forms')
		const customer = await addQuestion(
			page.request,
			form.id,
			'short',
			'Customer',
			{ isRequired: true, extraSettings: { hidden: true } },
		)
		const comment = await addQuestion(page.request, form.id, 'short', 'Comment')
		const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
			...(view === 'embed' ? { permissions: ['submit', 'embed'] } : {}),
		})
		const url = `apps/forms/${view}/${share.shareWith}`
		const visitor = await browser.newPage({ storageState: undefined, baseURL })
		const submitView = new SubmitSection(visitor)

		await visitor.goto(url)
		await expect(visitor.getByText(MESSAGE)).toBeVisible()
		await expect(submitView.submitButton).toBeHidden()

		for (const value of ['C-41', '', 'C-42']) {
			const loaded = visitor.waitForEvent('load')
			await visitor.goto(`${url}#${customer.correlationId}=${value}`)
			await loaded
			await expect(visitor.getByText(MESSAGE)).toHaveCount(value ? 0 : 1)
		}
		await expect(
			visitor.getByRole('listitem', { name: 'Question number 1' }),
		).toContainText('Comment')
		await expect(visitor.getByText('Customer')).toHaveCount(0)
		await expect(submitView.clearFormButton).toBeDisabled()

		await submitView.fillText('Comment', 'gone')
		await submitView.clearFormButton.click()
		await visitor
			.getByRole('dialog')
			.getByRole('button', { name: 'Clear' })
			.click()
		await expect(
			submitView.getQuestion('Comment').getByRole('textbox'),
		).toHaveValue('')
		await submitView.fillText('Comment', 'Hello')

		expect(await submitAnswers(visitor)).toEqual({
			[customer.id]: ['C-42'],
			[comment.id]: ['Hello'],
		})
		await visitor.close()
	})
}

test('An embedded form that needs a personal link tells its size', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(page.request, form.id, 'short', 'Customer', {
		isRequired: true,
		extraSettings: { hidden: true },
	})
	const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 3,
		permissions: ['submit', 'embed'],
	})
	await page.addInitScript(() => {
		window.addEventListener('message', ({ data }) => {
			if (data?.type === 'resize-iframe') {
				document.documentElement.dataset.sentHeight = data.payload.height
			}
		})
	})
	await page.goto(`apps/forms/embed/${share.shareWith}`)
	await expect(page.getByText(MESSAGE)).toBeVisible()
	await expect
		.poll(() =>
			page.evaluate(() =>
				Number(document.documentElement.dataset.sentHeight ?? 0),
			),
		)
		.toBeGreaterThan(100)
})

test('The link wins over a draft for hidden questions', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const customer = await addQuestion(page.request, form.id, 'short', 'Customer', {
		extraSettings: { hidden: true },
	})
	const comment = await addQuestion(page.request, form.id, 'short', 'Comment')
	const url = (value: string) =>
		`apps/forms/${form.hash}/submit#${customer.correlationId}=${value}`
	page.on('dialog', (dialog) => void dialog.accept())

	await page.goto(url('one'))
	await submitView.fillText('Comment', 'typed')
	await page.goto('about:blank')
	await page.goto(url('two'))
	expect(await submitAnswers(page)).toEqual({
		[customer.id]: ['two'],
		[comment.id]: ['typed'],
	})
})

test('Clearing the answers to a changed form still asks for the personal link', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const comment = await addQuestion(page.request, form.id, 'short', 'Comment')
	await addQuestion(page.request, form.id, 'short', 'Remark')
	page.on('dialog', (dialog) => void dialog.accept())
	await page.goto(`apps/forms/${form.hash}/submit`)
	await submitView.fillText('Comment', 'Hello')
	await api(page.request, 'DELETE', `/forms/${form.id}/questions/${comment.id}`)
	await addQuestion(page.request, form.id, 'short', 'Customer', {
		isRequired: true,
		extraSettings: { hidden: true },
	})

	await page.reload()
	await page
		.getByRole('dialog', { name: 'Clear form' })
		.getByRole('button', { name: 'Clear' })
		.click()
	await expect(page.getByText(MESSAGE)).toBeVisible()
	await expect(submitView.submitButton).toBeHidden()
})

test('Jumps follow a hidden question and sections with only hidden questions are skipped', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const add = (
		type: string,
		text: string,
		properties: Record<string, unknown> = {},
		options: Record<string, string[]> = {},
	) => addQuestion(page.request, form.id, type, text, properties, options)
	const hidden = { hidden: true }

	await add('section', 'Routing')
	const department = await add(
		'multiple_unique',
		'Department',
		{ isRequired: true, extraSettings: hidden },
		{ choice: ['Sales', 'Support'] },
	)
	const sales = await add('section', 'For sales')
	const budget = await add('short', 'Budget')
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${sales.id}`, {
		keyValuePairs: { extraSettings: { next: 'submit' } },
	})
	const support = await add('section', 'For support')
	const ticket = await add('short', 'Ticket', {
		isRequired: true,
		extraSettings: hidden,
	})
	const problem = await add('short', 'Problem')
	await api(
		page.request,
		'PATCH',
		`/forms/${form.id}/questions/${department.id}`,
		{
			keyValuePairs: {
				extraSettings: {
					...hidden,
					goTo: [
						{
							option: optionOf(department, 'Support').correlationId,
							target: support.correlationId,
						},
					],
				},
			},
		},
	)
	const url = (entries: [string, string][]) =>
		`apps/forms/${form.hash}/submit#${new URLSearchParams(entries)}`
	const toSales: [string, string] = [
		department.correlationId,
		optionOf(department, 'Sales').correlationId,
	]
	const toSupport: [string, string] = [
		department.correlationId,
		optionOf(department, 'Support').correlationId,
	]

	await page.goto(url([toSupport]))
	await expect(page.getByText(MESSAGE)).toBeVisible()

	await page.goto('about:blank')
	await page.goto(url([toSales]))
	await expect(submitView.getQuestion('Budget')).toBeVisible()
	await expect(page.getByRole('heading', { name: 'Routing' })).toHaveCount(0)
	await expect(submitView.submitButton).toBeVisible()
	await expect(submitView.backButton).toHaveCount(0)

	await page.goto('about:blank')
	await page.goto(url([toSupport, [ticket.correlationId, 'T-1']]))
	await expect(submitView.getQuestion('Budget')).toHaveCount(0)
	await submitView.fillText('Problem', 'Broken')
	const answers = await submitAnswers(page)
	expect(answers).toEqual({
		[department.id]: [String(optionOf(department, 'Support').id)],
		[ticket.id]: ['T-1'],
		[problem.id]: ['Broken'],
	})
	expect(answers).not.toHaveProperty(String(budget.id))
})

test('A path whose hidden question has no answer cannot be submitted', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const choice = await addQuestion(
		page.request,
		form.id,
		'multiple_unique',
		'Choice',
		{},
		{ choice: ['Yes', 'No'] },
	)
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${choice.id}`, {
		keyValuePairs: {
			extraSettings: {
				goTo: [
					{
						option: optionOf(choice, 'No').correlationId,
						target: 'submit',
					},
				],
			},
		},
	})
	await addQuestion(page.request, form.id, 'short', 'Customer', {
		isRequired: true,
		extraSettings: { hidden: true },
	})

	await page.goto(`apps/forms/${form.hash}/submit`)
	await submitView
		.getQuestion('Choice')
		.getByRole('radio', { name: 'Yes' })
		.check({ force: true })
	await submitView.submitButton.click()
	await expect(
		page.getByText('does not have all the information the form needs'),
	).toBeVisible()
	await expect(submitView.successMessage).toBeHidden()

	await submitView
		.getQuestion('Choice')
		.getByRole('radio', { name: 'No' })
		.check({ force: true })
	expect(await submitAnswers(page)).toEqual({
		[choice.id]: [String(optionOf(choice, 'No').id)],
	})
})

test('Hidden answers outside the limits of their question count as missing', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const code = await addQuestion(page.request, form.id, 'short', 'Code', {
		name: 'code',
		isRequired: true,
		extraSettings: { hidden: true, lengthMax: 4 },
	})
	const topics = await addQuestion(
		page.request,
		form.id,
		'multiple',
		'Topics',
		{ name: 'topics', extraSettings: { hidden: true, optionsLimitMax: 1 } },
		{ choice: ['A', 'B', 'C'] },
	)
	const choices = ['A', 'B']
		.map((text) => `topics=${optionOf(topics, text).correlationId}`)
		.join('&')

	for (const tooLong of ['47110', '1'.repeat(4097)]) {
		await page.goto(`apps/forms/${form.hash}/submit#code=${tooLong}`)
		await expect(page.getByText(MESSAGE)).toBeVisible()
		await page.goto('about:blank')
		await api(page.request, 'PATCH', `/forms/${form.id}/questions/${code.id}`, {
			keyValuePairs: { extraSettings: { hidden: true } },
		})
	}
	await addQuestion(page.request, form.id, 'short', 'Comment')
	await page.goto(`apps/forms/${form.hash}/submit#code=4711&${choices}`)
	await expect(submitView.getQuestion('Comment')).toBeVisible()
	expect(await submitAnswers(page)).toEqual({ [code.id]: ['4711'] })
})

test('An unanswered hidden question with jumps does not end the form', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const campaign = await addQuestion(
		page.request,
		form.id,
		'dropdown',
		'Campaign',
		{},
		{ choice: ['A'] },
	)
	const name = await addQuestion(page.request, form.id, 'short', 'Name')
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${campaign.id}`, {
		keyValuePairs: {
			extraSettings: {
				hidden: true,
				goTo: [
					{
						option: optionOf(campaign, 'A').correlationId,
						target: 'submit',
					},
				],
			},
		},
	})
	await page.goto(`apps/forms/${form.hash}/submit`)
	await submitView.fillText('Name', 'Alice')
	expect(await submitAnswers(page)).toEqual({ [name.id]: ['Alice'] })

	await page.goto(`apps/forms/${form.hash}/prefill`)
	await expect(submitView.getQuestion('Campaign')).toBeVisible()
	await expect(submitView.getQuestion('Name')).toBeVisible()

	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${campaign.id}`, {
		keyValuePairs: { isRequired: true },
	})
	await page.reload()
	await expect(submitView.getQuestion('Campaign')).toBeVisible()
	await expect(submitView.getQuestion('Name')).toHaveCount(0)
})

test('A draft of a question that is hidden now is dropped without a notice', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const campaign = await addQuestion(
		page.request,
		form.id,
		'dropdown',
		'Campaign',
		{},
		{ choice: ['A', 'B'] },
	)
	await addQuestion(page.request, form.id, 'short', 'Name')
	await page.goto(`apps/forms/${form.hash}/submit`)
	await expect(submitView.getQuestion('Name')).toBeVisible()
	const draft = {
		[campaign.id]: {
			value: [String(optionOf(campaign, 'A').id)],
			type: 'QuestionDropdown',
		},
	}
	await page.evaluate(
		([hash, value]) => {
			const uid = document.head.dataset.user
			localStorage.setItem(`nextcloud_forms_${uid}_${hash}`, value)
		},
		[form.hash, JSON.stringify(draft)],
	)
	await api(
		page.request,
		'DELETE',
		`/forms/${form.id}/questions/${campaign.id}/options/${optionOf(campaign, 'A').id}`,
	)
	const notice = page.getByText('The form has changed since your last visit.')
	await page.reload()
	await expect(notice).toBeVisible()

	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${campaign.id}`, {
		keyValuePairs: { extraSettings: { hidden: true } },
	})
	await page.reload()
	await expect(submitView.getQuestion('Name')).toBeVisible()
	await expect(notice).toHaveCount(0)
})

test('Editing a response shows hidden questions that need a new answer', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { allowEditSubmissions: true },
	})
	const phone = await addQuestion(page.request, form.id, 'short', 'Phone')
	const code = await addQuestion(page.request, form.id, 'short', 'Code')
	const campaign = await addQuestion(page.request, form.id, 'short', 'Campaign', {
		extraSettings: { hidden: true },
	})
	const season = await addQuestion(
		page.request,
		form.id,
		'dropdown',
		'Season',
		{ extraSettings: { hidden: true } },
		{ choice: ['Spring', 'Summer'] },
	)
	await api(page.request, 'POST', `/forms/${form.id}/submissions`, {
		answers: {
			[season.id]: [String(optionOf(season, 'Spring').id)],
			[phone.id]: ['1'],
			[code.id]: ['47110'],
			[campaign.id]: ['Spring'],
		},
	})
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${code.id}`, {
		keyValuePairs: { extraSettings: { hidden: true, lengthMax: 4 } },
	})
	await addQuestion(page.request, form.id, 'short', 'Course', {
		isRequired: true,
		extraSettings: { hidden: true },
	})
	await api(
		page.request,
		'DELETE',
		`/forms/${form.id}/questions/${season.id}/options/${optionOf(season, 'Spring').id}`,
	)
	const { submissions } = await api(
		page.request,
		'GET',
		`/forms/${form.id}/submissions`,
	)
	await page.goto(`apps/forms/${form.hash}/submit/${submissions[0].id}`)
	await page.getByRole('dialog').getByRole('button', { name: 'Abort' }).click()
	await expect(page.getByText(MESSAGE)).toHaveCount(0)
	await expect(page.getByText('does not show this question')).toHaveCount(0)
	await expect(submitView.getQuestion('Season')).toBeVisible()
	await expect(submitView.getQuestion('Campaign')).toHaveCount(0)
	await expect(page.getByText(/asterisk \(\*\)|mandatory/)).toBeVisible()
	await submitView.fillText('Code', '4711')
	await submitView.fillText('Course', '4711')
	await submitView.fillText('Phone', '2')
	const saved = waitForApiResponse(page, 'PUT')
	await submitView.submitButton.click()
	expect((await saved).ok()).toBe(true)
})

test('An anonymous form names the information a link adds', async ({ page }) => {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { isAnonymous: true },
	})
	await addQuestion(page.request, form.id, 'short', 'Customer', {
		name: 'customer',
		extraSettings: { hidden: true },
	})
	await addQuestion(page.request, form.id, 'short', 'Comment')
	const note = page.getByText('The link you used adds information')
	await page.goto(`apps/forms/${form.hash}/submit`)
	await expect(page.getByText('Responses are anonymous.')).toBeVisible()
	await expect(note).toHaveCount(0)
	await page.goto('about:blank')
	await page.goto(`apps/forms/${form.hash}/submit#customer=C-42`)
	await expect(note).toBeVisible()
})

test('A question is hidden in its menu and can still be filled in for a link', async ({
	page,
	submitView,
}) => {
	await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(page.request, form.id, 'short', 'Customer', {
		name: 'customer',
	})
	await addQuestion(page.request, form.id, 'file', 'Upload')
	await page.goto(`apps/forms/${form.hash}/edit`)

	const question = (number: number) =>
		page.getByRole('listitem', { name: `Question number ${number}` })
	await question(2).getByRole('button', { name: 'Actions' }).click()
	await expect(page.getByRole('checkbox', { name: 'Required' })).toBeVisible()
	await expect(page.getByRole('checkbox', { name: 'Hidden' })).toHaveCount(0)
	await page.keyboard.press('Escape')

	await question(1).getByRole('button', { name: 'Actions' }).click()
	await expect(page.getByRole('checkbox', { name: 'Hidden' })).not.toBeChecked()
	const saved = waitForApiResponse(page, 'PATCH')
	await page.getByText('Hidden', { exact: true }).click()
	expect((await saved).ok()).toBe(true)
	await expect(
		question(1).getByText('the form does not show this question'),
	).toHaveCount(2)
	await expect(
		question(1)
			.locator('[aria-live="polite"]')
			.filter({ hasText: 'the form does not show this question' }),
	).toHaveCount(1)

	await page.goto(`apps/forms/${form.hash}/submit`)
	await expect(submitView.submitButton).toBeVisible()
	await expect(submitView.getQuestion('Customer')).toHaveCount(0)

	await page.goto(`apps/forms/${form.hash}/prefill`)
	await expect(
		question(1).getByText('the form does not show this question'),
	).toBeVisible()
	await submitView.fillText('Customer', 'C-42')
	await page.getByRole('button', { name: 'Copy pre-filled link' }).click()
	await expect
		.poll(() => page.evaluate(() => navigator.clipboard.readText()))
		.toMatch(/#customer=C-42$/)
})

test('Copying a link without a required hidden answer names the question', async ({
	page,
	submitView,
}) => {
	await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(page.request, form.id, 'short', 'Customer', {
		isRequired: true,
		name: 'customer',
		extraSettings: { hidden: true },
	})
	await addQuestion(page.request, form.id, 'short', 'Campaign', {
		extraSettings: { hidden: true },
	})
	await page.goto(`apps/forms/${form.hash}/prefill`)
	const copy = page.getByRole('button', { name: 'Copy pre-filled link' })
	const copied = page.getByText('Form link copied', { exact: true })
	await copy.click()
	await expect(copied).toBeVisible()
	await expect(
		page.getByText('The link has no answer to "Customer".'),
	).toBeVisible()

	await page.reload()
	await submitView.fillText('Customer', 'C-42')
	await copy.click()
	await expect(copied).toBeVisible()
	await expect(page.getByText('The link has no answer to')).toHaveCount(0)
})

test('A hidden answer outside the limits of its question is not copied', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await addQuestion(page.request, form.id, 'short', 'Code', {
		extraSettings: { hidden: true, lengthMin: 4 },
	})
	await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
	await page.goto(`apps/forms/${form.hash}/prefill`)
	const copy = page.getByRole('button', { name: 'Copy pre-filled link' })
	const copied = page.getByText('Form link copied', { exact: true })

	await submitView.fillText('Code', '47')
	await copy.click()
	await expect(
		page.getByText('Correct or remove the answer to "Code"').last(),
	).toBeVisible()
	await expect(copied).toHaveCount(0)
	await submitView.fillText('Code', '4711')
	await copy.click()
	await expect(copied).toBeVisible()
})

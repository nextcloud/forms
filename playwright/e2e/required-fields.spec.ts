/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { test as topBarTest } from '../support/fixtures/topBar.ts'
import { api } from '../support/helpers.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(
	randomUserTest,
	appNavigationTest,
	formTest,
	topBarTest,
	submitTest,
)

test('A required dropdown shows its error while another field is invalid', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	for (const [type, text] of [
		['short', 'Your name'],
		['dropdown', 'Your city'],
	]) {
		const question = await api(
			page.request,
			'POST',
			`/forms/${form.id}/questions`,
			{ type, text },
		)
		if (type === 'dropdown') {
			await api(
				page.request,
				'POST',
				`/forms/${form.id}/questions/${question.id}/options`,
				{ optionTexts: ['Berlin', 'Stuttgart'] },
			)
		}
		await api(
			page.request,
			'PATCH',
			`/forms/${form.id}/questions/${question.id}`,
			{ keyValuePairs: { isRequired: true } },
		)
	}
	await page.goto(`apps/forms/${form.hash}/submit`)

	await submitView.submitButton.click()
	const city = submitView.getQuestion('Your city')
	await expect(city.getByText('You must answer this question')).toBeVisible()
	await expect(
		submitView.getQuestion('Your name').getByRole('textbox'),
	).toBeFocused()
})

test.describe('Required field validation', () => {
	// Setup: create form with 2 questions, mark the first as required
	test.beforeEach(async ({ page, appNavigation, form }) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Required fields test')

		// Add a required short answer
		await form.addQuestion(QuestionType.ShortAnswer)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('Required field')

		await questions[0].toggleRequired()

		// Add a non-required question
		await form.addQuestion(QuestionType.ShortAnswer)
		const questions2 = await form.getQuestions()
		await questions2[1].fillTitle('Optional field')
	})

	test('Submit with empty required field shows validation error', async ({
		topBar,
		submitView,
	}) => {
		await topBar.toggleView(FormsView.View)

		// Fill only the optional field
		await submitView.fillText('Optional field', 'some text')

		// Try to submit — should fail due to required field
		await submitView.submitButton.click()

		// The form should NOT show success message (submission blocked by HTML5 validation)
		await expect(submitView.successMessage).not.toBeVisible()
	})

	test('Submit brings an empty required field out of view into focus', async ({
		page,
		topBar,
		submitView,
	}) => {
		await page.setViewportSize({ width: 420, height: 400 })
		await topBar.toggleView(FormsView.View)

		await submitView.submitButton.click()

		const input = submitView.getQuestion('Required field').getByRole('textbox')
		await expect(input).toBeFocused()
		await expect(input).toBeInViewport()
	})

	test('Submit succeeds after filling required field', async ({
		topBar,
		submitView,
	}) => {
		await topBar.toggleView(FormsView.View)

		await submitView.fillText('Required field', 'my answer')
		await submitView.submit()
		await expect(submitView.successMessage).toBeVisible()
	})
})

test('A required linear scale clears its error once a value is picked', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const scale = await api(page.request, 'POST', `/forms/${form.id}/questions`, {
		type: 'linearscale',
		text: 'Rate the event',
	})
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${scale.id}`, {
		keyValuePairs: { isRequired: true },
	})
	await page.goto(`apps/forms/${form.hash}/submit`)

	await submitView.submitButton.click()
	const question = submitView.getQuestion('Rate the event')
	await expect(question.getByText('You must answer this question')).toBeVisible()

	await submitView.checkRadio('Rate the event', '3')
	await expect(question.getByText('You must answer this question')).toBeHidden()
	await expect(question.getByRole('radio').first()).not.toHaveAttribute(
		'aria-invalid',
	)
})

test('The error of a question is part of the description of its fields', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const questions: Record<string, string> = {
		short: 'Your name',
		multiple: 'Your pets',
		linearscale: 'Rate the event',
		datepoll: 'When can we meet?',
		color: 'Your favorite color',
	}
	const optionTexts: Record<string, string[]> = {
		multiple: ['One', 'Two'],
		datepoll: ['1800000000'],
	}
	for (const [type, text] of Object.entries(questions)) {
		const question = await api(
			page.request,
			'POST',
			`/forms/${form.id}/questions`,
			{
				type,
				text,
			},
		)
		if (optionTexts[type]) {
			await api(
				page.request,
				'POST',
				`/forms/${form.id}/questions/${question.id}/options`,
				{ optionTexts: optionTexts[type] },
			)
		}
		await api(
			page.request,
			'PATCH',
			`/forms/${form.id}/questions/${question.id}`,
			{ keyValuePairs: { isRequired: true } },
		)
	}
	await page.goto(`apps/forms/${form.hash}/submit`)

	await submitView.submitButton.click()
	const error = /You must answer this question/
	await expect(
		submitView.getQuestion('Your name').getByRole('textbox'),
	).toHaveAccessibleDescription(error)
	await expect(
		submitView.getQuestion('Your pets').getByRole('checkbox').first(),
	).toHaveAccessibleDescription(error)
	await expect(
		submitView.getQuestion('Rate the event').getByRole('radio').first(),
	).toHaveAccessibleDescription(error)
	await expect(
		submitView.getQuestion('When can we meet?').getByRole('radio').first(),
	).toHaveAccessibleDescription(error)
	const colorButton = submitView
		.getQuestion('Your favorite color')
		.getByRole('button', { name: 'Pick a color' })
	await expect(colorButton).toHaveAccessibleDescription(error)
	await colorButton.click()
	await expect(colorButton).toHaveAttribute('aria-expanded', 'true')
	await expect(page.getByRole('dialog', { name: 'Color picker' })).toBeVisible()
	await colorButton.click()
	await expect(colorButton).toHaveAttribute('aria-expanded', 'false')
	await expect(colorButton).toHaveAccessibleDescription(error)

	await submitView.fillText('Your name', 'Ada')
	await expect(
		submitView.getQuestion('Your name').getByRole('textbox'),
	).not.toHaveAccessibleDescription(error)
})

test('Questions whose fields cannot be marked as required say it in their description', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const questions: [string, string, Record<string, string[]>][] = [
		['color', 'Your favorite color', {}],
		['ranking', 'Your ranking of pets', { choice: ['Cat', 'Dog'] }],
		['datepoll', 'When can we meet?', { choice: ['1800000000'] }],
		['grid', 'Rate the food', { row: ['Soup'], column: ['Good', 'Bad'] }],
	]
	const ids: number[] = []
	for (const [type, text, options] of questions) {
		const question = await api(
			page.request,
			'POST',
			`/forms/${form.id}/questions`,
			{ type, text, ...(type === 'grid' && { subtype: 'radio' }) },
		)
		ids.push(question.id)
		for (const [optionType, optionTexts] of Object.entries(options)) {
			await api(
				page.request,
				'POST',
				`/forms/${form.id}/questions/${question.id}/options`,
				{ optionTexts, optionType },
			)
		}
	}
	const setRequired = async (isRequired: boolean) => {
		for (const id of ids) {
			await api(page.request, 'PATCH', `/forms/${form.id}/questions/${id}`, {
				keyValuePairs: { isRequired, description: 'Help' },
			})
		}
	}
	const answers = [
		submitView
			.getQuestion('Your favorite color')
			.getByRole('button', { name: 'Pick a color' }),
		...questions
			.slice(1)
			.map(([, text]) => page.getByRole('group', { name: text })),
	]

	await setRequired(true)
	await page.goto(`apps/forms/${form.hash}/submit`)
	for (const answer of answers) {
		await expect(answer).toHaveAccessibleDescription('Required Help')
	}

	await setRequired(false)
	await page.reload()
	for (const answer of answers) {
		await expect(answer).toHaveAccessibleDescription('Help')
	}
})

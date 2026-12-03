/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'
import {
	LinearScaleSubtype,
	QuestionType,
} from '../support/sections/QuestionType.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest)

test.describe('Question editing lifecycle', () => {
	test.beforeEach(async ({ page, appNavigation, form }) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Editing test form')
	})

	const questionTypes = [
		QuestionType.ShortAnswer,
		QuestionType.LongAnswer,
		QuestionType.Checkboxes,
		QuestionType.RadioButtons,
		QuestionType.Dropdown,
		QuestionType.Date,
		QuestionType.LinearScale,
		QuestionType.Color,
	]

	for (const type of questionTypes) {
		test(`Add a ${type} question`, async ({ form }) => {
			await form.addQuestion(
				type,
				type === QuestionType.LinearScale
					? LinearScaleSubtype.Numbers
					: undefined,
			)

			const questions = await form.getQuestions()
			expect(questions).toHaveLength(1)
			await expect(questions[0].titleInput).toBeVisible()
		})
	}

	test('Edit question title and description', async ({ form }) => {
		await form.addQuestion(QuestionType.ShortAnswer)

		const questions = await form.getQuestions()
		const question = questions[0]

		await question.fillTitle('What is your name?')
		await expect(question.titleInput).toHaveValue('What is your name?')

		await question.fillDescription('Please enter your full name')
		await expect(question.descriptionInput).toHaveValue(
			'Please enter your full name',
		)
	})

	test('Shows the rendered question description once the field is left', async ({
		form,
	}) => {
		await form.addQuestion(QuestionType.ShortAnswer)

		const question = (await form.getQuestions())[0]
		await question.fillDescription('Please enter your **full** name')
		await question.titleInput.focus()

		const preview = question.section.locator(
			'.question__header__description__preview',
		)
		await expect(question.descriptionInput).toBeHidden()
		await expect(preview.locator('strong')).toHaveText('full')

		await preview.click()
		await expect(question.descriptionInput).toBeFocused()
		await expect(question.descriptionInput).toHaveValue(
			'Please enter your **full** name',
		)
	})

	test('Add answer options to a checkbox question', async ({ form }) => {
		await form.addQuestion(QuestionType.Checkboxes)

		const questions = await form.getQuestions()
		const question = questions[0]

		await question.addAnswer('Option A')
		await question.addAnswer('Option B')
		await question.addAnswer('Option C')

		await expect(question.answerInputs).toHaveCount(3)
	})

	test('Delete a question', async ({ page, form }) => {
		await form.addQuestion(QuestionType.ShortAnswer)
		await form.addQuestion(QuestionType.LongAnswer)

		let questions = await form.getQuestions()
		expect(questions).toHaveLength(2)
		await questions[0].fillTitle('First question')
		await questions[1].fillTitle('Second question')

		await questions[0].delete()

		// Wait for Vue to re-render after deletion before taking a snapshot
		await expect(
			page.getByRole('listitem', { name: /Question number \d+/i }),
		).toHaveCount(1)
		questions = await form.getQuestions()
		await expect(questions[0].titleInput).toHaveValue('Second question')
	})

	test('Saves the value of a setting chosen last in quick succession', async ({
		form,
		page,
	}) => {
		await form.addQuestion(QuestionType.LinearScale, LinearScaleSubtype.Numbers)
		const question = (await form.getQuestions())[0]
		await question.openActionsMenu()
		const highest = page.getByRole('combobox', { name: 'Highest value' })
		const saved = page.waitForResponse(
			(response) =>
				response.request().method() === 'PATCH'
				&& response.request().postDataJSON()?.keyValuePairs?.extraSettings
					!== undefined,
		)

		await highest.click()
		await page.getByRole('option', { name: '7', exact: true }).click()
		await highest.click()
		await page.getByRole('option', { name: '5', exact: true }).click()
		expect((await saved).ok()).toBeTruthy()

		await page.reload()
		await expect(
			page
				.getByRole('listitem', { name: /Question number \d+/i })
				.getByRole('radio'),
		).toHaveCount(5)
	})

	test('Clone a question', async ({ form }) => {
		await form.addQuestion(QuestionType.Checkboxes)

		const questions = await form.getQuestions()
		const question = questions[0]
		await question.fillTitle('Favorite colors')
		await question.addAnswer('Red')
		await question.addAnswer('Blue')

		await question.clone()

		const updatedQuestions = await form.getQuestions()
		expect(updatedQuestions).toHaveLength(2)

		// The clone should have the same title and options
		const clone = updatedQuestions[1]
		await expect(clone.titleInput).toHaveValue('Favorite colors')
		await expect(clone.answerInputs).toHaveCount(2)
	})
})

test('The editor warns about changing questions once the form has responses', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const question = await api(page.request, 'POST', `/forms/${form.id}/questions`, {
		type: 'short',
		text: 'Name',
	})
	const warning = page.getByText('This form already has 1 response.')

	await page.goto(`apps/forms/${form.hash}/edit`)
	await expect(page.getByRole('textbox', { name: 'Form title' })).toBeVisible()
	await expect(warning).toHaveCount(0)

	await api(page.request, 'POST', `/forms/${form.id}/submissions`, {
		answers: { [question.id]: ['Jane'] },
	})
	await page.reload()
	await expect(warning).toBeVisible()
})

/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as topBarTest } from '../support/fixtures/topBar.ts'
import { waitForApiResponse } from '../support/helpers.ts'
import {
	GridSubtype,
	LinearScaleSubtype,
	QuestionType,
} from '../support/sections/QuestionType.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest, topBarTest)

test.beforeEach(async ({ page }) => {
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await page.waitForURL(/apps\/forms\/$/)
})

test('The sub menu of a question type names its back entry', async ({
	appNavigation,
	form,
	page,
}) => {
	await appNavigation.clickNewForm()
	await form.fillTitle('Test form')

	await form.newQuestionButton.click()
	await page
		.getByRole('menuitem', { name: QuestionType.Grid, exact: true })
		.click()
	await expect(page.getByRole('menuitem').first()).toHaveAccessibleName(
		'Grid, back to all question types',
	)
})

test.describe('Accessibility: aria attributes on question inputs', () => {
	test('Short answer with description has aria-labelledby and aria-describedby', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.ShortAnswer)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('My question')
		await questions[0].fillDescription('Some context')
		await expect(questions[0].descriptionInput).toHaveAccessibleName(
			'Description of question number 1',
		)

		const answer = questions[0].section.locator('.question__content input')
		await expect(answer).not.toHaveAttribute('aria-labelledby')
		await expect(answer).not.toHaveAttribute('aria-describedby')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const input = question.getByRole('textbox')

		await expect(input).toHaveAttribute('aria-labelledby', 'q1_title')
		await expect(input).toHaveAttribute('aria-describedby', 'q1_desc')

		await expect(page.getByRole('heading', { name: 'My question' })).toHaveId(
			'q1_title',
		)
		await expect(page.locator('#q1_desc')).toContainText('Some context')
	})

	test('Short answer without description has aria-labelledby but no aria-describedby', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.ShortAnswer)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('My question')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const input = question.getByRole('textbox')

		await expect(input).toHaveAttribute('aria-labelledby', 'q1_title')
		await expect(input).not.toHaveAttribute('aria-describedby')
	})

	test('Checkboxes fieldset with description has aria-labelledby and aria-describedby', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.Checkboxes)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('My checkbox question')
		await questions[0].fillDescription('Pick one or more')
		await questions[0].addAnswer('Option 1')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const fieldset = question.getByRole('group').first()

		await expect(fieldset).toHaveAttribute('aria-labelledby', 'q1_title')
		await expect(fieldset).toHaveAttribute('aria-describedby', 'q1_desc')
	})

	test('Long answer with description has aria-labelledby and aria-describedby', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.LongAnswer)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('My long question')
		await questions[0].fillDescription('Please elaborate')

		const answer = questions[0].section.locator('.question__content textarea')
		await expect(answer).not.toHaveAttribute('aria-labelledby')
		await expect(answer).not.toHaveAttribute('aria-describedby')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const textarea = question.getByRole('textbox')

		await expect(textarea).toHaveAttribute('aria-labelledby', 'q1_title')
		await expect(textarea).toHaveAttribute('aria-describedby', 'q1_desc')

		await expect(
			page.getByRole('heading', { name: 'My long question' }),
		).toHaveId('q1_title')
		await expect(page.locator('#q1_desc')).toContainText('Please elaborate')
	})

	test('Dropdown with description has aria-describedby', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.Dropdown)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('My dropdown question')
		await questions[0].fillDescription('Choose an option')
		await questions[0].addAnswer('Option 1')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const group = question.getByRole('group').first()

		await expect(group).toHaveAttribute('aria-labelledby', 'q1_title')
		await expect(group).toHaveAttribute('aria-describedby', 'q1_desc')

		await expect(
			page.getByRole('heading', { name: 'My dropdown question' }),
		).toHaveId('q1_title')
		await expect(page.locator('#q1_desc')).toContainText('Choose an option')
		await expect(question.getByRole('combobox')).toHaveAccessibleName(
			'My dropdown question',
		)
	})

	test('Date question with description has aria-labelledby and aria-describedby', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.Date)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('My date question')
		await questions[0].fillDescription('Pick a date')

		const answer = questions[0].section.locator(
			'.question__content[role="group"]',
		)
		await expect(answer).not.toHaveAttribute('aria-labelledby')
		await expect(answer).not.toHaveAttribute('aria-describedby')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const group = question.getByRole('group').first()

		await expect(group).toHaveAttribute('aria-labelledby', 'q1_title')
		await expect(group).toHaveAttribute('aria-describedby', 'q1_desc')

		await expect(
			page.getByRole('heading', { name: 'My date question' }),
		).toHaveId('q1_title')
		await expect(page.locator('#q1_desc')).toContainText('Pick a date')
		await expect(question.getByRole('textbox')).toHaveAccessibleName(
			'My date question',
		)
	})

	test('Linear scale question with description has aria-labelledby and aria-describedby', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.LinearScale, LinearScaleSubtype.Numbers)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('Rate your experience')
		await questions[0].fillDescription('From 1 to 5')
		await expect(
			questions[0].section.getByRole('textbox', {
				name: 'Label for lowest value',
				exact: true,
			}),
		).toBeVisible()
		await expect(
			questions[0].section.getByRole('textbox', {
				name: 'Label for highest value',
				exact: true,
			}),
		).toBeVisible()
		const savedLabel = waitForApiResponse(page, 'PATCH')
		await questions[0].section
			.getByRole('textbox', { name: 'Label for lowest value', exact: true })
			.fill("Don't agree & leave")
		await savedLabel
		await expect(
			questions[0].section.locator('fieldset.question-linear-scale__options'),
		).not.toHaveAttribute('aria-labelledby')
		await expect(
			questions[0].section.getByRole('radio').first(),
		).not.toHaveAttribute('aria-describedby')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const fieldset = question.getByRole('group').first()

		await expect(fieldset).toHaveAttribute('aria-labelledby', 'q1_title')
		await expect(fieldset).toHaveAttribute('aria-describedby', 'q1_desc')
		await expect(fieldset.locator('legend')).toHaveText(
			"From Don't agree & leave to Strongly agree",
		)
		const radios = fieldset.getByRole('radio')
		await expect(radios.first()).toHaveAccessibleName('1')
		await expect(radios.first()).not.toHaveAttribute('aria-labelledby')
		await expect(radios.first()).toHaveAccessibleDescription(
			"Don't agree & leave",
		)
		await expect(radios.last()).toHaveAccessibleDescription('Strongly agree')

		await expect(
			page.getByRole('heading', { name: 'Rate your experience' }),
		).toHaveId('q1_title')
		await expect(page.locator('#q1_desc')).toContainText('From 1 to 5')
	})

	test('File question with description has aria-labelledby and aria-describedby', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.File)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('My file question')
		await questions[0].fillDescription('Upload your file')

		const answer = questions[0].section.locator('.question__input-wrapper')
		await expect(answer).not.toHaveAttribute('aria-labelledby')
		await expect(answer).not.toHaveAttribute('aria-describedby')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const group = question.getByRole('group').first()

		await expect(group).toHaveAttribute('aria-labelledby', 'q1_title')
		await expect(group).toHaveAttribute('aria-describedby', 'q1_desc')

		await expect(
			page.getByRole('heading', { name: 'My file question' }),
		).toHaveId('q1_title')
		await expect(page.locator('#q1_desc')).toContainText('Upload your file')
	})

	test('File question opens the picker from the field and its named button', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.File)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('My file question')
		await expect(
			questions[0].section.getByText('Add new file as answer', {
				exact: true,
			}),
		).toHaveCSS('cursor', 'default')

		await topBar.toggleView(FormsView.View)

		let fileChooserCount = 0
		page.on('filechooser', () => fileChooserCount++)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const button = question.getByRole('button', { name: 'Upload a file' })
		const label = question.getByText('Add new file as answer', { exact: true })
		const labelBox = await label.boundingBox()
		const buttonBox = await button.boundingBox()
		if (!labelBox || !buttonBox) {
			throw new Error('Expected the upload label and button to be visible')
		}

		const gapStart = labelBox.x + labelBox.width
		expect(buttonBox.x).toBeGreaterThan(gapStart)
		await Promise.all([
			page.waitForEvent('filechooser'),
			page.mouse.click(
				(gapStart + buttonBox.x) / 2,
				buttonBox.y + buttonBox.height / 2,
			),
		])
		await Promise.all([page.waitForEvent('filechooser'), button.press('Enter')])
		expect(fileChooserCount).toBe(2)
	})

	test('Color question with description has aria-labelledby and aria-describedby', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.Color)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('My color question')
		await questions[0].fillDescription('Pick a color')

		const answer = questions[0].section.locator(
			'.question__content[role="group"]',
		)
		await expect(answer).not.toHaveAttribute('aria-labelledby')
		await expect(answer).not.toHaveAttribute('aria-describedby')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const group = question.getByRole('group').first()

		await expect(group).toHaveAttribute('aria-labelledby', 'q1_title')
		await expect(group).not.toHaveAttribute('aria-describedby')
		await expect(
			question.getByRole('button', { name: 'Pick a color' }),
		).toHaveAttribute('aria-describedby', 'q1_desc')

		await expect(
			page.getByRole('heading', { name: 'My color question' }),
		).toHaveId('q1_title')
		await expect(page.locator('#q1_desc')).toContainText('Pick a color')
	})

	test('The picked color is shown as text and describes the button', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.Color)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('My color question')
		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const button = question.getByRole('button', { name: 'Pick a color' })
		await expect(button).not.toHaveAttribute('aria-describedby')

		await button.click()
		await page.getByRole('radio', { name: 'Gold' }).press('Space')
		await page.getByRole('button', { name: 'Choose', exact: true }).click()

		await expect(question.getByText(/^#[0-9a-f]{6}$/i)).toBeVisible()
		await expect(button).toHaveAccessibleDescription(/^#[0-9a-f]{6}$/i)

		await question.getByRole('button', { name: 'Clear selected color' }).click()
		await expect(button).not.toHaveAttribute('aria-describedby')
	})

	test('Grid cells are named by row and column', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.Grid, GridSubtype.RadioButtons)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('Satisfaction')
		await questions[0].addColumn('Good')
		await questions[0].addRow('Service')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		await expect(
			question.getByRole('radio', { name: 'Service, Good' }),
		).toBeAttached()
	})

	test('Ranking question groups two named lists instead of a list of non-items', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.addQuestion(QuestionType.Ranking)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('Rank snacks')
		await questions[0].addAnswer('Pretzels')
		await questions[0].addAnswer('Popcorn')

		await topBar.toggleView(FormsView.View)

		const question = page.getByRole('listitem', { name: /Question number 1/ })
		const group = question.getByRole('group', { name: /Rank snacks/ })
		const unrankedList = group.getByRole('list', {
			name: 'Unranked options',
		})
		const rankedList = group.getByRole('list', { name: 'Your ranking' })

		await expect(unrankedList).toBeVisible()
		await expect(unrankedList).toHaveAttribute('role', 'list')
		// The empty ranked list has no role to avoid an empty list role
		await expect(rankedList).toBeAttached()
		await expect(rankedList).not.toHaveAttribute('role', 'list')

		await group.getByRole('button', { name: 'Pretzels' }).click()
		await expect(rankedList).toHaveAttribute('role', 'list')
		await expect(rankedList).toBeVisible()
	})
})

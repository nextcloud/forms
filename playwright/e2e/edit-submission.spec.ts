/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as resultsTest } from '../support/fixtures/results.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { test as topBarTest } from '../support/fixtures/topBar.ts'
import { api } from '../support/helpers.ts'
import { GridSubtype, QuestionType } from '../support/sections/QuestionType.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(
	randomUserTest,
	appNavigationTest,
	formTest,
	topBarTest,
	submitTest,
	resultsTest,
)

test.describe('Edit submission', () => {
	// Setup: create a form with grid questions and submit a response
	test.beforeEach(async ({ page, appNavigation, form, topBar, submitView }) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Edit submission test form')

		// Add a checkbox grid question
		await form.addQuestion(QuestionType.Grid, GridSubtype.Checkboxes)
		const questions1 = await form.getQuestions()
		await questions1[0].fillTitle('Skills matrix')
		await questions1[0].addColumn('Python')
		await questions1[0].addColumn('PHP')
		await questions1[0].addRow('Beginner')
		await questions1[0].addRow('Expert')

		// Add a radio grid question
		await form.addQuestion(QuestionType.Grid, GridSubtype.RadioButtons)
		const questions2 = await form.getQuestions()
		await questions2[1].fillTitle('Satisfaction')
		await questions2[1].addColumn('Good')
		await questions2[1].addColumn('Bad')
		await questions2[1].addRow('Service')
		await questions2[1].addRow('Price')

		// Switch to View mode and submit a response
		await topBar.toggleView(FormsView.View)
		await submitView.checkGridCell('Skills matrix', 'Beginner', 'Python')
		await submitView.checkGridCell('Skills matrix', 'Expert', 'PHP')
		await submitView.checkGridCell('Satisfaction', 'Service', 'Good')
		await submitView.submit()
		await expect(submitView.successMessage).toBeVisible()
	})

	test('Grid answers are restored when editing a submission', async ({
		page,
		resultsView,
		submitView,
	}) => {
		// Open the submission for editing from the responses tab
		await page.goto(page.url().replace(/\/submit.*$/, '/results'))
		await resultsView.switchToResponses()
		await resultsView.editSubmission()

		// Previously submitted grid answers are restored
		await expect(
			await submitView.getGridCellInput('Skills matrix', 'Beginner', 'Python'),
		).toBeChecked()
		await expect(
			await submitView.getGridCellInput('Skills matrix', 'Expert', 'PHP'),
		).toBeChecked()
		await expect(
			await submitView.getGridCellInput('Skills matrix', 'Beginner', 'PHP'),
		).not.toBeChecked()
		await expect(
			await submitView.getGridCellInput('Satisfaction', 'Service', 'Good'),
		).toBeChecked()

		// The restored submission can be edited and submitted again
		await submitView.checkGridCell('Skills matrix', 'Beginner', 'PHP')
		await submitView.submit()
		await expect(submitView.successMessage).toBeVisible()
	})

	test('The draft of a form opened from the navigation while editing a submission is restored', async ({
		page,
		appNavigation,
		form,
		topBar,
		resultsView,
		submitView,
	}) => {
		const resultsUrl = page.url().replace(/\/submit.*$/, '/results')
		await appNavigation.clickNewForm()
		await expect(form.titleField).toHaveValue('')
		await form.fillTitle('Draft form')
		await form.addQuestion(QuestionType.ShortAnswer)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('Pet name')
		await topBar.toggleView(FormsView.View)
		await submitView.fillText('Pet name', 'Rex')

		page.once('dialog', (dialog) => dialog.accept())
		await page.goto(resultsUrl)
		await resultsView.switchToResponses()
		await resultsView.editSubmission()
		await expect(
			await submitView.getGridCellInput('Skills matrix', 'Beginner', 'Python'),
		).toBeChecked()
		await appNavigation.getOwnForm('Draft form').click()
		const leave = page
			.getByRole('dialog', { name: 'Leave form' })
			.getByRole('button', { name: 'Leave' })
		await expect(leave).toHaveClass(/button-vue--error/)
		await leave.click()

		await expect(
			submitView.getQuestion('Pet name').getByRole('textbox'),
		).toHaveValue('Rex')
		await expect(page.getByRole('dialog', { name: 'Clear form' })).toHaveCount(0)
	})
})

test('Editing a response keeps the draft of a new one', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { allowEditSubmissions: true, submitMultiple: true },
	})
	const question = await api(page.request, 'POST', `/forms/${form.id}/questions`, {
		type: 'short',
		text: 'Pet name',
	})
	await api(page.request, 'POST', `/forms/${form.id}/submissions`, {
		answers: { [question.id]: ['Bello'] },
	})
	const { submissions } = await api(
		page.request,
		'GET',
		`/forms/${form.id}/submissions`,
	)
	const field = submitView.getQuestion('Pet name').getByRole('textbox')
	page.on('dialog', (dialog) => void dialog.accept())

	await page.goto(`apps/forms/${form.hash}/submit`)
	await submitView.fillText('Pet name', 'Rex')
	await page.goto(`apps/forms/${form.hash}/submit/${submissions[0].id}`)
	await expect(field).toHaveValue('Bello')
	await submitView.fillText('Pet name', 'Bella')
	await submitView.submit()

	await page.goto(`apps/forms/${form.hash}/submit`)
	await expect(field).toHaveValue('Rex')
})

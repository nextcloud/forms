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
import { QuestionType } from '../support/sections/QuestionType.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(
	randomUserTest,
	appNavigationTest,
	formTest,
	topBarTest,
	submitTest,
	resultsTest,
)

test.describe('Edit submission with files', () => {
	test.beforeEach(async ({ page, appNavigation, form, topBar, submitView }) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Edit submission files test form')

		await form.addQuestion(QuestionType.File)
		const questions1 = await form.getQuestions()
		await questions1[0].fillTitle('Bills')
		await questions1[0].toggleRequired()

		await form.addQuestion(QuestionType.File)
		const questions2 = await form.getQuestions()
		await questions2[1].fillTitle('Letters')

		await topBar.toggleView(FormsView.View)
		await submitView.uploadFile('Bills', 'bill.txt', 'Bill')
		await submitView.uploadFile('Letters', 'letter.txt', 'Letter')
		await submitView.submit()
		await expect(submitView.successMessage).toBeVisible()
	})

	test('Stored files are kept when editing a submission', async ({
		page,
		resultsView,
		submitView,
	}) => {
		const resultsUrl = page.url().replace(/\/submit.*$/, '/results')
		await page.goto(resultsUrl)
		await resultsView.switchToResponses()
		await resultsView.editSubmission()

		await expect(submitView.getQuestion('Bills')).toContainText('bill.txt')
		await expect(submitView.getQuestion('Letters')).toContainText('letter.txt')

		const response = await submitView.submit()
		expect(response.status()).toBe(200)
		await expect(submitView.successMessage).toBeVisible()

		await page.goto(resultsUrl)
		await resultsView.switchToResponses()
		const submission = page.locator('.submission').first()
		await expect(submission).toContainText('bill.txt')
		await expect(submission).toContainText('letter.txt')
	})

	test('A stored file can be removed when editing a submission', async ({
		page,
		resultsView,
		submitView,
	}) => {
		const resultsUrl = page.url().replace(/\/submit.*$/, '/results')
		await page.goto(resultsUrl)
		await resultsView.switchToResponses()
		await resultsView.editSubmission()

		await submitView.deleteFile('Letters', 'letter.txt')
		const response = await submitView.submit()
		expect(response.status()).toBe(200)
		await expect(submitView.successMessage).toBeVisible()

		await page.goto(resultsUrl)
		await resultsView.switchToResponses()
		const submission = page.locator('.submission').first()
		await expect(submission).toContainText('bill.txt')
		await expect(submission).not.toContainText('letter.txt')
	})

	test('Clearing the form removes the stored files when editing a submission', async ({
		page,
		resultsView,
		submitView,
	}) => {
		const resultsUrl = page.url().replace(/\/submit.*$/, '/results')
		await page.goto(resultsUrl)
		await resultsView.switchToResponses()
		await resultsView.editSubmission()

		await submitView.clearForm()
		await submitView.uploadFile('Bills', 'invoice.txt', 'Invoice')
		const response = await submitView.submit()
		expect(response.status()).toBe(200)
		await expect(submitView.successMessage).toBeVisible()

		await page.goto(resultsUrl)
		await resultsView.switchToResponses()
		const submission = page.locator('.submission').first()
		await expect(submission).toContainText('invoice.txt')
		await expect(submission).not.toContainText('bill.txt')
		await expect(submission).not.toContainText('letter.txt')
	})
})

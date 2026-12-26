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
import { api, waitForApiResponse } from '../support/helpers.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(
	randomUserTest,
	appNavigationTest,
	formTest,
	topBarTest,
	submitTest,
)

test.describe('Form settings', () => {
	// Setup: create a form with one question, open the Settings sidebar tab
	test.beforeEach(async ({ page, appNavigation, form }) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Settings test form')

		await form.addQuestion(QuestionType.ShortAnswer)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('Your answer')

		// Open sidebar and switch to Settings tab
		await page.getByRole('button', { name: /Share/ }).click()
		const settingsTab = page.getByRole('tab', { name: /Settings/ })
		await settingsTab.click()
		await expect(page.getByRole('radio', { name: 'Open' })).toBeChecked()
	})

	test('Focusing the submission message preview opens its field', async ({
		page,
	}) => {
		const enabled = waitForApiResponse(page, 'PATCH')
		await page
			.getByRole('switch', { name: 'Custom submission message' })
			.click({ force: true })
		await enabled
		const message = page.getByRole('textbox', {
			name: 'Custom submission message',
		})
		await message.fill('Thank **you**')
		const saved = waitForApiResponse(page, 'PATCH')
		await message.blur()
		await saved

		const preview = page.locator('.submission-message__output')
		await expect(preview.locator('strong')).toHaveText('you')

		await preview.focus()
		await expect(
			page.locator('textarea.submission-message__input'),
		).toBeFocused()
	})

	test('The limit of responses only takes whole numbers', async ({ page }) => {
		const enabled = waitForApiResponse(page, 'PATCH')
		await page
			.getByRole('switch', { name: 'Limit number of responses' })
			.click({ force: true })
		await enabled
		const limit = page.getByRole('spinbutton', {
			name: 'Maximum number of responses',
		})
		await expect(limit).toHaveValue('1')
		await expect(limit).not.toHaveAttribute('aria-invalid')

		for (const value of ['', '0', '-5', '2.5', '2147483648']) {
			await limit.fill(value)
			await expect(limit).toHaveAttribute('aria-invalid', 'true')
			await expect(limit).toHaveAccessibleDescription(
				/Enter a whole number from 1 to/,
			)
		}

		await limit.fill('')
		const saved = page.waitForResponse(
			(response) =>
				response.request().method() === 'PATCH'
				&& (response.request().postData() ?? '').includes(':1000'),
		)
		await limit.pressSequentially('1e3')
		await saved
		await expect(limit).toHaveValue('1000')
		await expect(limit).not.toHaveAttribute('aria-invalid')
	})

	test('Closing a form blocks submissions', async ({ page, topBar }) => {
		const saved = waitForApiResponse(page, 'PATCH')
		await page.getByRole('radio', { name: 'Closed' }).click({ force: true })
		await saved

		await topBar.toggleView(FormsView.View)

		// NcEmptyContent renders with role="note" — scope to main to avoid
		// matching the "Form closed" status text in the sidebar navigation.
		const main = page.getByRole('main')
		await expect(main.getByText('Form closed')).toBeVisible()
		await expect(
			main.getByText('This form was closed and is no longer taking responses'),
		).toBeVisible()
	})

	test('Reopening a closed form allows submissions', async ({
		page,
		topBar,
		submitView,
	}) => {
		// Close the form
		const closed = waitForApiResponse(page, 'PATCH')
		await page.getByRole('radio', { name: 'Closed' }).click({ force: true })
		await closed

		// Reopen the form
		const reopened = waitForApiResponse(page, 'PATCH')
		await page.getByRole('radio', { name: 'Open' }).click({ force: true })
		await reopened

		await topBar.toggleView(FormsView.View)

		// Form should be accessible — questions visible and submit button present
		await expect(submitView.submitButton).toBeVisible()
	})

	test('Opening date in the future blocks submissions', async ({
		page,
		topBar,
		appNavigation,
	}) => {
		const saved = waitForApiResponse(page, 'PATCH')
		await page
			.getByRole('switch', { name: /Set opening date/ })
			.click({ force: true })
		await saved

		await expect(appNavigation.getOwnForm(/Settings test form/)).toContainText(
			/Opens in/,
		)

		await topBar.toggleView(FormsView.View)

		const main = page.getByRole('main')
		await expect(main.getByText('Form not yet open')).toBeVisible()
		await expect(main.getByText(/This form will open on/)).toBeVisible()
	})

	test('Removing the opening date allows submissions', async ({
		page,
		topBar,
		submitView,
	}) => {
		const set = waitForApiResponse(page, 'PATCH')
		await page
			.getByRole('switch', { name: /Set opening date/ })
			.click({ force: true })
		await set

		const removed = waitForApiResponse(page, 'PATCH')
		await page
			.getByRole('switch', { name: /Set opening date/ })
			.click({ force: true })
		await removed

		await topBar.toggleView(FormsView.View)

		await expect(submitView.submitButton).toBeVisible()
	})

	test('Anonymous mode shows anonymous message on submit view', async ({
		page,
		topBar,
	}) => {
		const saved = waitForApiResponse(page, 'PATCH')
		await page
			.getByRole('switch', { name: /Store responses anonymously/ })
			.click({ force: true })
		await saved

		await topBar.toggleView(FormsView.View)

		await expect(page.getByText('Responses are anonymous.')).toBeVisible()
	})

	test('Non-anonymous mode shows account-connected message on edit view', async ({
		page,
	}) => {
		// The Create (edit) view always shows this message when anonymous
		// is off, because the editor is always in a logged-in context.
		// The Submit route doesn't receive isLoggedIn from the router, so
		// the message only appears on the edit view.
		await expect(
			page.getByText('Responses are connected to your account.'),
		).toBeVisible()
	})
})

test.describe('Form settings on a phone', () => {
	test('The sidebar fits into the content area', async ({ page }) => {
		const form = await api(page.request, 'POST', '/forms')
		await page.setViewportSize({ width: 390, height: 844 })
		await page.goto(`apps/forms/${form.hash}/edit`)

		await page.getByRole('button', { name: 'Share form' }).click()
		await page.getByRole('tab', { name: /Settings/ }).click()
		await expect(page.getByRole('radio', { name: 'Open' })).toBeVisible()

		const content = await page.locator('#content-vue').boundingBox()
		const sidebar = await page.locator('aside.app-sidebar').boundingBox()
		const heading = await page
			.getByRole('heading', { name: 'Form settings' })
			.boundingBox()
		expect(content).not.toBeNull()
		expect(sidebar).not.toBeNull()
		expect(heading).not.toBeNull()
		expect(sidebar!.x).toBeGreaterThanOrEqual(content!.x)
		expect(sidebar!.x + sidebar!.width).toBeLessThanOrEqual(
			content!.x + content!.width,
		)
		expect(heading!.x).toBeGreaterThanOrEqual(content!.x)
	})
})

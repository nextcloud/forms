/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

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

	/**
	 * Hold back changes of the settings of forms until they are refused
	 *
	 * @param page the page
	 * @return the keys of the changes, and a function that refuses the open ones
	 */
	async function holdChanges(
		page: Page,
	): Promise<{ changes: string[]; refuse: () => void }> {
		const changes: string[] = []
		const open: (() => void)[] = []
		await page.route(/\/api\/v3\/forms\/\d+$/, async (route) => {
			if (route.request().method() !== 'PATCH') {
				return route.fallback()
			}
			const answered = new Promise<void>((resolve) => open.push(resolve))
			changes.push(
				...Object.keys(route.request().postDataJSON().keyValuePairs),
			)
			await answered
			await route.fulfill({ status: 403 })
		})
		return {
			changes,
			refuse: () => open.splice(0).forEach((answer) => answer()),
		}
	}

	test('A refused setting is set back', async ({ page }) => {
		const { changes, refuse } = await holdChanges(page)
		const limit = page.getByRole('switch', { name: 'Limit number of responses' })
		await limit.click({ force: true })
		await expect(limit).toBeChecked()
		await expect.poll(() => changes).toEqual(['maxSubmissions'])
		refuse()
		await expect(limit).not.toBeChecked()

		await limit.click({ force: true })
		await expect(limit).toBeChecked()
		await limit.click({ force: true })
		await expect.poll(() => changes).toHaveLength(3)
		refuse()
		await page.waitForTimeout(600)
		await expect(limit).not.toBeChecked()

		const message = page.getByRole('switch', {
			name: 'Custom submission message',
		})
		await message.click({ force: true })
		await expect(message).toBeChecked()
		await expect.poll(() => changes).toHaveLength(4)
		refuse()
		await expect(message).not.toBeChecked()

		await page.getByRole('tab', { name: /Sharing/ }).click()
		const permitAll = page.getByRole('switch', {
			name: 'All logged in accounts',
		})
		await permitAll.click({ force: true })
		await expect(permitAll).toBeChecked()
		await expect.poll(() => changes).toHaveLength(5)
		refuse()
		await expect(permitAll).not.toBeChecked()
	})

	test('A refused text stays in its field', async ({ page }) => {
		const enabled = waitForApiResponse(page, 'PATCH')
		await page
			.getByRole('switch', { name: 'Custom submission message' })
			.click({ force: true })
		await enabled
		const { changes, refuse } = await holdChanges(page)
		const message = page.getByRole('textbox', {
			name: 'Custom submission message',
		})
		await message.fill('Thank you')
		await message.blur()
		await expect.poll(() => changes).toEqual(['submissionMessage'])
		refuse()

		await expect(page.getByText('Error while saving form')).toBeVisible()
		await expect(page.getByText('Thank you')).toBeVisible()

		const messageSwitch = page.getByRole('switch', {
			name: 'Custom submission message',
		})
		await messageSwitch.click({ force: true })
		await expect.poll(() => changes).toHaveLength(2)
		refuse()
		await expect(messageSwitch).toBeChecked()
		await expect(page.getByText('Thank you')).toHaveCount(0)
	})

	test('A refused setting is set back to what an earlier change saved', async ({
		page,
	}) => {
		const answered: boolean[] = []
		let release = () => {}
		const released = new Promise<void>((resolve) => (release = resolve))
		await page.route(/\/api\/v3\/forms\/\d+$/, async (route) => {
			if (route.request().method() !== 'PATCH') {
				return route.fallback()
			}
			const isFirst =
				route.request().postDataJSON().keyValuePairs.maxSubmissions !== null
			if (isFirst) {
				await released
				await route.continue()
			} else {
				await route.fulfill({ status: 500 })
			}
			answered.push(isFirst)
		})

		const limit = page.getByRole('switch', { name: 'Limit number of responses' })
		await limit.click({ force: true })
		await expect(limit).toBeChecked()
		await limit.click({ force: true })
		await expect(limit).not.toBeChecked()
		await expect.poll(() => answered).toEqual([false])
		release()

		await expect(limit).toBeChecked()
		expect(answered).toEqual([false, true])
	})

	test('A refused recipient of the confirmation email is not sent again', async ({
		page,
		form,
	}) => {
		const hash = page.url().match(/apps\/forms\/([^/]+)/)?.[1]
		const forms = await api(page.request, 'GET', '/forms')
		const { id } = forms.find((listed: { hash: string }) => listed.hash === hash)
		const [question] = (await api(page.request, 'GET', `/forms/${id}`)).questions
		await api(page.request, 'PATCH', `/forms/${id}/questions/${question.id}`, {
			keyValuePairs: { extraSettings: { validationType: 'email' } },
		})
		await api(page.request, 'PATCH', `/forms/${id}`, {
			keyValuePairs: { confirmationEmailQuestionId: question.id },
		})
		await page.reload()
		await page.getByRole('button', { name: /Share/ }).click()
		await expect(page.getByRole('textbox', { name: /title of/i })).toBeVisible()
		const { changes, refuse } = await holdChanges(page)

		const [emailQuestion] = await form.getQuestions()
		await emailQuestion.delete()

		await expect.poll(() => changes).toEqual(['confirmationEmailQuestionId'])
		refuse()
		await page.waitForTimeout(1500)
		expect(changes).toHaveLength(1)
	})

	test('A new email question receives the confirmation email', async ({
		page,
		form,
	}) => {
		await page.route(/\/api\/v3\/forms\/\d+$/, async (route) => {
			if (route.request().method() !== 'GET') {
				return route.fallback()
			}
			const response = await route.fetch()
			const json = await response.json()
			json.ocs.data.confirmationEmailEnabled = true
			await route.fulfill({ response, json })
		})
		await page.reload()
		await expect(page.getByRole('textbox', { name: /title of/i })).toBeVisible()

		const saved = page.waitForResponse(
			(response) =>
				response.request().method() === 'PATCH'
				&& /\/api\/v3\/forms\/\d+$/.test(response.url()),
		)
		let release = () => {}
		const released = new Promise<void>((resolve) => (release = resolve))
		await page.route(/\/questions\/\d+$/, async (route) => {
			await released
			await route.continue()
		})
		const [question] = await form.getQuestions()
		const titleSent = page.waitForRequest(/\/questions\/\d+$/)
		await question.titleInput.fill('Your email address')
		await titleSent
		await question.section.getByRole('button', { name: /Input types/ }).click()
		await page.getByRole('menuitemradio', { name: 'Email address' }).click()

		await page.waitForTimeout(600)
		release()
		const response = await saved
		expect(response.status()).toBe(200)
		expect(Object.keys(response.request().postDataJSON().keyValuePairs)).toEqual(
			['confirmationEmailQuestionId'],
		)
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

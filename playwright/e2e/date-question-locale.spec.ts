/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { runOcc } from '@nextcloud/e2e-test-server/docker'
import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest)

const OCS_HEADERS = { 'OCS-APIRequest': 'true', Accept: 'application/json' }

test.describe('Date question with a locale using non-Latin digits', () => {
	test.beforeAll(async () => {
		await runOcc(['config:system:delete', 'force_locale'])
	})

	test.afterAll(async () => {
		await runOcc(['config:system:set', 'force_locale', '--value', 'en_US'])
	})

	test.beforeEach(async ({ page }) => {
		const userResponse = await page.request.get('../ocs/v2.php/cloud/user', {
			headers: OCS_HEADERS,
		})
		const { id } = (await userResponse.json()).ocs.data
		const localeResponse = await page.request.put(
			`../ocs/v2.php/cloud/users/${id}`,
			{
				headers: OCS_HEADERS,
				form: { key: 'locale', value: 'ar_SA' },
			},
		)
		expect(localeResponse.ok()).toBeTruthy()
	})

	test('Submits the date with Latin digits', async ({
		page,
		appNavigation,
		form,
	}) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Locale date form')
		await form.addQuestion(QuestionType.Date)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('Appointment')

		await page.waitForTimeout(1000)
		await page.goto(page.url().replace(/\/edit$/, '/submit'))
		await page
			.getByRole('listitem')
			.filter({ has: page.getByRole('heading', { name: 'Appointment' }) })
			.getByRole('textbox')
			.click()
		await page
			.locator('.mx-datepicker-main td.cell:not(.not-current-month)')
			.getByText('15', { exact: true })
			.click()

		const [response] = await Promise.all([
			page.waitForResponse(
				(r) =>
					r.request().method() === 'POST'
					&& r.url().includes('/submissions'),
			),
			page.getByRole('button', { name: 'Submit' }).click(),
		])
		const answers = response.request().postDataJSON().answers
		expect(Object.values(answers)[0]).toEqual([
			expect.stringMatching(/^\d{4}-\d{2}-15$/),
		])
		await expect(
			page.getByText('Thank you for completing the form!'),
		).toBeVisible()
	})
})

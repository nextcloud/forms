/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, submitTest)

/**
 * Create a form with one question and open it to answer.
 *
 * @param page the page
 * @param type the question type
 * @param properties the properties of the question
 * @return the id of the question
 */
async function openQuestion(
	page: Page,
	type: string,
	properties: Record<string, unknown>,
): Promise<number> {
	const form = await api(page.request, 'POST', '/forms')
	const question = await api(page.request, 'POST', `/forms/${form.id}/questions`, {
		type,
		text: 'When',
	})
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${question.id}`, {
		keyValuePairs: properties,
	})
	await page.goto(`apps/forms/${form.hash}/submit`)
	return question.id
}

test('The allowed dates are shown and checked before sending', async ({
	page,
	submitView,
}) => {
	const id = await openQuestion(page, 'date', {
		extraSettings: { dateMin: '2027-03-01', dateMax: '2027-03-31' },
	})
	const question = submitView.getQuestion('When')
	const input = question.locator('input')
	const hint = /^Enter a date from 0?3\/0?1\/2027 to 0?3\/31\/2027$/
	await expect(input).toHaveAttribute('type', 'date')
	await expect(input).toHaveAccessibleName('When')
	await expect(input).toHaveAccessibleDescription(hint)

	await input.fill('2027-04-01')
	await submitView.submitButton.click()
	await expect(input).toHaveAttribute('aria-invalid', 'true')
	await expect(input).toHaveAccessibleErrorMessage(hint)
	await expect(input).toBeFocused()

	await input.fill('2027-03-31')
	await expect(input).not.toHaveAttribute('aria-invalid')
	const response = await submitView.submit()
	expect(response.request().postDataJSON().answers).toEqual({
		[id]: ['2027-03-31'],
	})
	await expect(submitView.successMessage).toBeVisible()
})

test('A range has two fields that are checked together', async ({
	page,
	submitView,
}) => {
	const id = await openQuestion(page, 'date', {
		extraSettings: { dateRange: true },
	})
	const group = submitView.getQuestion('When').getByRole('group', { name: 'When' })
	const from = group.getByLabel('From')
	const to = group.getByLabel('To')

	await from.fill('2027-03-10')
	await submitView.submitButton.click()
	await expect(to).toHaveAccessibleErrorMessage('Fill in the start and the end')
	await expect(to).toBeFocused()

	await to.fill('2027-03-09')
	await expect(to).toHaveAccessibleErrorMessage(
		'The end must not be before the start',
	)
	await submitView.submitButton.click()
	await expect(submitView.successMessage).toBeHidden()

	await to.fill('2027-03-10')
	await expect(to).not.toHaveAttribute('aria-invalid')
	const response = await submitView.submit()
	expect(response.request().postDataJSON().answers).toEqual({
		[id]: ['2027-03-10', '2027-03-10'],
	})
})

test('A required date is asked for', async ({ page, submitView }) => {
	await openQuestion(page, 'date', { isRequired: true })
	const input = submitView.getQuestion('When').locator('input')
	await submitView.submitButton.click()
	await expect(input).toHaveAccessibleErrorMessage('You must answer this question')
	await expect(input).toBeFocused()
})

test('A time outside the allowed range is refused', async ({ page, submitView }) => {
	await openQuestion(page, 'time', { extraSettings: { timeMin: '08:00' } })
	const input = submitView.getQuestion('When').locator('input')
	await expect(input).toHaveAttribute('type', 'time')
	await input.fill('07:59')
	await submitView.submitButton.click()
	await expect(input).toHaveAccessibleErrorMessage(
		/^Enter a time from 8:00 AM on$/,
	)
	await expect(submitView.successMessage).toBeHidden()
})

/**
 * Create a form and open its settings.
 *
 * @param page the page
 * @param properties the properties of the form
 */
async function openSettings(
	page: Page,
	properties: Record<string, unknown>,
): Promise<void> {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Park survey', ...properties },
	})
	await page.goto(`apps/forms/${form.hash}/edit`)
	await expect(page.getByRole('textbox', { name: 'Form title' })).toHaveValue(
		'Park survey',
	)
	await page.getByRole('button', { name: 'Open sidebar' }).click()
	await page.getByRole('tab', { name: 'Settings' }).click()
}

test('The opening date is saved on leaving the field', async ({ page }) => {
	await openSettings(page, { opens: Math.floor(Date.now() / 1000) + 24 * 60 * 60 })
	const saves: unknown[] = []
	page.on('request', (request) => {
		if (request.method() === 'PATCH') {
			saves.push(request.postDataJSON().keyValuePairs)
		}
	})
	const field = page.getByRole('textbox', { name: 'Opening date' })

	await field.fill('2020-01-01T10:00')
	await field.blur()
	await expect(page.getByText(/Enter a date from/)).toBeVisible()
	expect(saves).toHaveLength(0)

	const year = new Date().getFullYear() + 1
	await field.fill(`${year}-05-04T10:00`)
	expect(saves).toHaveLength(0)
	await field.blur()
	await expect(page.getByText(new RegExp(`Opens on .*${year}`))).toBeVisible()
	await expect(async () => {
		expect(saves).toEqual([{ opens: expect.any(Number) }])
	}).toPass()
})

test('Saving the opening date keeps an expiration date being typed', async ({
	page,
}) => {
	const day = 24 * 60 * 60
	const now = Math.floor(Date.now() / 1000)
	await openSettings(page, { opens: now + day, expires: now + 900 * day })
	let save = () => {}
	const typed = new Promise<void>((resolve) => {
		save = resolve
	})
	await page.route(/\/forms\/\d+$/, async (route) => {
		await typed
		await route.continue()
	})
	const year = new Date().getFullYear() + 1
	const opening = page.getByRole('textbox', { name: 'Opening date' })
	const expiration = page.getByRole('textbox', { name: 'Expiration date' })

	await opening.fill(`${year}-05-04T10:00`)
	await expiration.focus()
	await expiration.fill(`${year}-06-04T10:00`)
	const saved = page.waitForResponse(
		(response) => response.request().method() === 'PATCH',
	)
	save()
	await saved
	await expect(page.getByText(new RegExp(`Opens on .*${year}`))).toBeVisible()
	await expect(expiration).toHaveValue(`${year}-06-04T10:00`)
})

test.describe('In a time zone that had an offset with seconds', () => {
	test.use({ timezoneId: 'America/New_York' })

	test('Typing the year keeps the time', async ({ page }) => {
		const year = new Date().getFullYear() + 1
		const opens = Date.parse(`${year}-05-04T14:00:00Z`) / 1000
		await openSettings(page, { opens })
		const field = page.getByRole('textbox', { name: 'Opening date' })
		await expect(field).toHaveValue(`${year}-05-04T10:00`)

		await field.focus()
		await field.pressSequentially(`0504${year + 1}`)
		await expect(field).toHaveValue(`${year + 1}-05-04T10:00`)
		const saved = page.waitForRequest((request) => request.method() === 'PATCH')
		await field.blur()
		expect((await saved).postDataJSON().keyValuePairs).toEqual({
			opens: Date.parse(`${year + 1}-05-04T14:00:00Z`) / 1000,
		})
	})
})

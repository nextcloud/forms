/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, formTest)

const RULE =
	'Technical name must start with a lowercase letter and only contain lowercase letters, numbers, and underscores.'

/**
 * Create a form with a short question and a radio question with two options, and open its editor
 *
 * @param page the page of the logged in user
 */
async function createForm(page: Page) {
	const created = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${created.id}`, {
		keyValuePairs: { title: 'Technical names' },
	})
	const email = await api(page.request, 'POST', `/forms/${created.id}/questions`, {
		type: 'short',
		text: 'Email',
	})
	await api(page.request, 'PATCH', `/forms/${created.id}/questions/${email.id}`, {
		keyValuePairs: { name: 'email' },
	})
	const colour = await api(
		page.request,
		'POST',
		`/forms/${created.id}/questions`,
		{ type: 'multiple_unique', text: 'Colour' },
	)
	await api(
		page.request,
		'POST',
		`/forms/${created.id}/questions/${colour.id}/options`,
		{ optionTexts: ['Red', 'Blue'] },
	)
	await page.goto(`apps/forms/${created.hash}/edit`)
	await expect(page.getByRole('button', { name: 'Option actions' })).toHaveCount(2)
	return created.id as number
}

test.describe('Technical names', () => {
	test('Checks the technical name of a question', async ({ page, form }) => {
		const formId = await createForm(page)
		const question = (await form.getQuestions())[1]
		const field = page.getByRole('textbox', {
			name: 'Technical name of the question',
		})

		await question.openActionsMenu()
		await field.fill('Colour')
		await expect(page.getByText(RULE)).toBeVisible()
		await expect(field).toHaveAttribute('aria-invalid', 'true')
		await expect(field).toHaveAccessibleDescription(RULE)
		await field.fill('email')
		await expect(
			page.getByText('This technical name is already used.'),
		).toBeVisible()

		const saved = page.waitForResponse(
			(response) =>
				response.request().method() === 'PATCH'
				&& response.url().includes('/questions/'),
		)
		await field.fill('favourite_colour')
		await expect(page.getByText(RULE)).toHaveCount(0)
		await expect(
			page.getByText('This technical name is already used.'),
		).toHaveCount(0)
		expect((await saved).ok()).toBeTruthy()

		const stored = await api(page.request, 'GET', `/forms/${formId}`)
		expect(
			stored.questions.map(
				(storedQuestion: { name: string }) => storedQuestion.name,
			),
		).toEqual(['email', 'favourite_colour'])
	})

	test('Suggests technical names from the texts', async ({ page, form }) => {
		const formId = await createForm(page)
		const question = (await form.getQuestions())[1]
		const saved = (path: string) =>
			page.waitForResponse(
				(response) =>
					response.request().method() === 'PATCH'
					&& response.url().includes(path),
			)

		await question.openActionsMenu()
		const questionName = page.getByRole('textbox', {
			name: 'Technical name of the question',
		})
		await expect(questionName).toHaveAttribute('placeholder', 'colour')
		await expect(questionName).toHaveAccessibleDescription(
			'Press Enter to use the suggested name colour',
		)
		const questionSaved = saved('/questions/')
		await page
			.getByRole('button', { name: 'Use the suggested name colour' })
			.click()
		expect((await questionSaved).ok()).toBeTruthy()
		await page.keyboard.press('Escape')

		await question.section
			.getByRole('button', { name: 'Option actions' })
			.nth(0)
			.click()
		const optionSaved = saved('/options/')
		await page
			.getByRole('button', { name: 'Use the suggested name red' })
			.click()
		expect((await optionSaved).ok()).toBeTruthy()

		const stored = await api(page.request, 'GET', `/forms/${formId}`)
		expect(stored.questions[1].name).toBe('colour')
		expect(stored.questions[1].options[0].name).toBe('red')

		await api(
			page.request,
			'POST',
			`/forms/${formId}/questions/${stored.questions[1].id}/options`,
			{ optionTexts: ['Red!'] },
		)
		await page.reload()
		const menus = page.getByRole('button', { name: 'Option actions' })
		await expect(menus).toHaveCount(3)
		await menus.nth(2).click()
		await expect(
			page.getByRole('textbox', { name: 'Technical name of the option' }),
		).toHaveAttribute('placeholder', 'red_2')
	})

	test('Sets the technical name of an option', async ({ page, form }) => {
		const formId = await createForm(page)
		const question = (await form.getQuestions())[1]
		const menus = question.section.getByRole('button', {
			name: 'Option actions',
		})
		const field = page.getByRole('textbox', {
			name: 'Technical name of the option',
		})

		await menus.nth(1).click()
		await field.fill('other')
		await expect(
			page.getByText('The technical name "other" is reserved.'),
		).toBeVisible()
		await expect(field).toHaveAttribute('aria-invalid', 'true')
		await expect(field).toHaveAccessibleDescription(
			'The technical name "other" is reserved.',
		)
		const saved = page.waitForResponse(
			(response) =>
				response.request().method() === 'PATCH'
				&& response.url().includes('/options/'),
		)
		await field.fill('blue')
		expect((await saved).ok()).toBeTruthy()
		await page.keyboard.press('Escape')

		await menus.nth(0).click()
		await field.fill('blue')
		await expect(
			page.getByText('This technical name is already used.'),
		).toBeVisible()
		await page.keyboard.press('Escape')

		await menus.nth(1).click()
		const cleared = page.waitForResponse(
			(response) =>
				response.request().method() === 'PATCH'
				&& response.url().includes('/options/'),
		)
		await field.fill('')
		expect((await cleared).ok()).toBeTruthy()

		const stored = await api(page.request, 'GET', `/forms/${formId}`)
		expect(
			stored.questions[1].options.map(
				(option: { name: string }) => option.name,
			),
		).toEqual(['', ''])
	})
})

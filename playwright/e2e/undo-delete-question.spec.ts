/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest)

interface Question {
	id: number
	type: string
	text: string
	options: { text: string }[]
}

/**
 * Create a form with questions and open it in the editor
 *
 * @param page the current page
 * @param questions the type and the title of each question
 */
async function openForm(page: Page, questions: [string, string][]) {
	const form = await api(page.request, 'POST', '/forms')
	const ids: number[] = []
	for (const [type, text] of questions) {
		const question = await api(
			page.request,
			'POST',
			`/forms/${form.id}/questions`,
			{ type, text },
		)
		ids.push(question.id)
	}
	const open = () => page.goto(`apps/forms/${form.hash}/edit`)
	const load = (): Promise<Question[]> =>
		api(page.request, 'GET', `/forms/${form.id}/questions`)
	return { form, ids, open, load }
}

/**
 * Delete a question with the keyboard
 *
 * @param page the current page
 * @param number the number of the question
 */
async function deleteQuestion(page: Page, number: number): Promise<void> {
	await page
		.getByRole('listitem', { name: `Question number ${number}` })
		.getByRole('button', { name: 'Actions', exact: true })
		.press('Enter')
	await page.getByRole('button', { name: 'Delete question' }).press('Enter')
}

function titles(page: Page) {
	return page
		.getByRole('textbox', { name: /^Title of (question|section) number/ })
		.evaluateAll((fields) =>
			fields.map((field) => (field as HTMLInputElement).value),
		)
}

function undoButton(page: Page, title: string) {
	return page
		.locator('.deleted-question', { hasText: `Question "${title}" was deleted` })
		.getByRole('button', { name: 'Undo' })
}

test('A deleted question returns to its place with its options', async ({
	page,
}) => {
	const { form, ids, open, load } = await openForm(page, [
		['short', 'First'],
		['multiple', 'Second'],
		['short', 'Third'],
	])
	await api(
		page.request,
		'POST',
		`/forms/${form.id}/questions/${ids[1]}/options`,
		{ optionTexts: ['Cat', 'Dog'] },
	)
	await open()

	await deleteQuestion(page, 2)
	const undo = undoButton(page, 'Second')
	await expect(undo).toBeFocused()
	await expect(undo).toHaveAccessibleDescription('Question "Second" was deleted')
	await expect.poll(() => titles(page)).toEqual(['First', 'Third'])

	await undo.press('Enter')
	await expect(
		page.getByRole('textbox', { name: 'Title of question number 2' }),
	).toBeFocused()
	await expect(undo).toHaveCount(0)
	expect(await titles(page)).toEqual(['First', 'Second', 'Third'])
	await expect(
		page
			.getByRole('listitem', { name: 'Question number 2' })
			.getByRole('textbox', { name: 'The text of option 1' }),
	).toHaveValue('Cat')
	const questions = await load()
	expect(questions.map(({ id }) => id)).toEqual(ids)
	expect(questions[1].options.map(({ text }) => text)).toEqual(['Cat', 'Dog'])
})

test('Several deleted questions return to their places in any order', async ({
	page,
}) => {
	const { ids, open, load } = await openForm(page, [
		['short', 'First'],
		['short', 'Second'],
		['short', 'Third'],
		['short', 'Fourth'],
	])
	await open()

	await deleteQuestion(page, 3)
	await expect(undoButton(page, 'Third')).toBeFocused()
	await deleteQuestion(page, 2)
	await expect(undoButton(page, 'Second')).toBeFocused()
	await deleteQuestion(page, 1)
	await expect(undoButton(page, 'First')).toBeFocused()
	await expect.poll(() => titles(page)).toEqual(['Fourth'])
	await expect(page.locator('.deleted-question p')).toHaveText([
		'Question "First" was deleted',
		'Question "Second" was deleted',
		'Question "Third" was deleted',
	])

	for (const title of ['Second', 'Third', 'First']) {
		await expect(undoButton(page, title)).toHaveCount(1)
		await undoButton(page, title).press('Enter')
		await expect(undoButton(page, title)).toHaveCount(0)
	}
	expect(await titles(page)).toEqual(['First', 'Second', 'Third', 'Fourth'])
	expect((await load()).map(({ id }) => id)).toEqual(ids)
})

test('The only question and the last question can be restored', async ({ page }) => {
	const { ids, open, load } = await openForm(page, [
		['short', 'First'],
		['short', 'Second'],
	])
	await open()

	await deleteQuestion(page, 2)
	await undoButton(page, 'Second').press('Enter')
	await expect.poll(() => titles(page)).toEqual(['First', 'Second'])

	await deleteQuestion(page, 2)
	await expect(undoButton(page, 'Second')).toBeFocused()
	await deleteQuestion(page, 1)
	await expect(undoButton(page, 'First')).toBeFocused()
	await expect(undoButton(page, 'Second')).toHaveCount(1)
	await undoButton(page, 'Second').press('Enter')
	await expect.poll(() => titles(page)).toEqual(['Second'])
	await undoButton(page, 'First').press('Enter')
	await expect.poll(() => titles(page)).toEqual(['First', 'Second'])
	expect((await load()).map(({ id }) => id)).toEqual(ids)
})

test('A question of a section returns into its section', async ({ page }) => {
	const { ids, open, load } = await openForm(page, [
		['section', 'Part one'],
		['short', 'First'],
		['section', 'Part two'],
		['short', 'Second'],
	])
	await open()

	await deleteQuestion(page, 1)
	await expect(undoButton(page, 'First')).toBeFocused()
	await undoButton(page, 'First').press('Enter')
	await expect
		.poll(() => titles(page))
		.toEqual(['Part one', 'First', 'Part two', 'Second'])
	expect((await load()).map(({ id }) => id)).toEqual(ids)
})

test('The question for the confirmation e-mail is used again after restoring it', async ({
	page,
}) => {
	const { form, ids, open } = await openForm(page, [['short', 'E-mail']])
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${ids[0]}`, {
		keyValuePairs: { extraSettings: { validationType: 'email' } },
	})
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { confirmationEmailQuestionId: ids[0] },
	})
	await open()

	await deleteQuestion(page, 1)
	await undoButton(page, 'E-mail').press('Enter')
	await expect(async () => {
		const restored = await api(page.request, 'GET', `/forms/${form.id}`)
		expect(restored.confirmationEmailQuestionId).toBe(ids[0])
	}).toPass()
})

test('A question that could not be deleted stays, without an undo button', async ({
	page,
}) => {
	const { open } = await openForm(page, [['short', 'First']])
	await open()
	await page.route('**/api/v3/forms/*/questions/*', (route) =>
		route.request().method() === 'DELETE'
			? route.fulfill({ status: 500, body: '{}' })
			: route.continue(),
	)

	await deleteQuestion(page, 1)
	await expect(
		page.getByText('There was an error while removing the question'),
	).toBeVisible()
	expect(await titles(page)).toEqual(['First'])
	await expect(page.getByRole('button', { name: 'Undo' })).toHaveCount(0)
})

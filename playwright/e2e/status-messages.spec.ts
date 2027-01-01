/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

import { expect } from '@playwright/test'
import { test } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

/**
 * Create a form with questions
 *
 * @param page the current page
 * @param questions the type and the title of each question
 */
async function createForm(page: Page, questions: [string, string][]) {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Park survey', submitMultiple: true },
	})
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
	return { form, ids }
}

/**
 * Get the live region with a text
 *
 * @param scope the page or the part of it with the live region
 * @param text the whole text
 */
function status(scope: Page | Locator, text: string) {
	return scope
		.locator('[aria-live="polite"]')
		.filter({ hasText: new RegExp(`^\\s*${text}\\s*$`) })
}

test('Searching the responses announces how many were found', async ({ page }) => {
	const { form, ids } = await createForm(page, [['short', 'Your name']])
	for (const answer of ['Alice', 'Alina', 'Bob']) {
		await api(page.request, 'POST', `/forms/${form.id}/submissions`, {
			answers: { [ids[0]]: [answer] },
		})
	}
	await page.goto(`apps/forms/${form.hash}/results/responses`)
	await expect(status(page, '3 responses')).toBeAttached()

	const search = page.getByRole('textbox', { name: 'Search' })
	await search.fill('Ali')
	await expect(status(page, '2 responses')).toBeAttached()
	await search.fill('Zoe')
	await expect(status(page, 'No responses found')).toBeAttached()
	await search.fill('')
	await expect(status(page, '3 responses')).toBeAttached()
})

test('Moving a question announces its new position in the section', async ({
	page,
}) => {
	const { form } = await createForm(page, [
		['section', 'You'],
		['short', 'First'],
		['short', 'Second'],
		['section', 'Details'],
		['short', 'Third'],
	])
	await page.goto(`apps/forms/${form.hash}/edit`)
	const press = (question: number, direction: string) =>
		page
			.getByRole('listitem', { name: `Question number ${question}` })
			.getByRole('button', { name: `Move question ${direction}` })
			.press('Enter')

	await press(1, 'down')
	await expect(
		status(page, 'First moved to position 2 of 2 in section 1'),
	).toBeAttached()
	await press(2, 'up')
	await expect(
		status(page, 'First moved to position 1 of 2 in section 1'),
	).toBeAttached()
	await press(2, 'down')
	await expect(
		status(page, 'Second moved to position 1 of 2 in section 2'),
	).toBeAttached()
})

test('Moving a question announces its new position in a form without sections', async ({
	page,
}) => {
	const { form } = await createForm(page, [
		['short', 'First'],
		['short', ''],
	])
	await page.goto(`apps/forms/${form.hash}/edit`)

	await page
		.getByRole('listitem', { name: 'Question number 2' })
		.getByRole('button', { name: 'Move question up' })
		.press('Enter')
	await expect(
		status(page, 'Untitled question moved to position 1 of 2'),
	).toBeAttached()
})

test('Ranking announces the position of an option and its removal', async ({
	page,
}) => {
	const { form, ids } = await createForm(page, [['ranking', 'Your pets']])
	await api(
		page.request,
		'POST',
		`/forms/${form.id}/questions/${ids[0]}/options`,
		{ optionTexts: ['Cat', 'Dog & "Fox"'] },
	)
	await page.goto(`apps/forms/${form.hash}/submit`)
	const question = page.getByRole('group', { name: 'Your pets' })

	await question.getByRole('button', { name: 'Cat' }).press('Enter')
	await expect(status(question, 'Cat moved to position 1 of 1')).toBeAttached()
	await question.getByRole('button', { name: 'Dog' }).press('Enter')
	await expect(
		status(question, 'Dog & "Fox" moved to position 2 of 2'),
	).toBeAttached()

	await question
		.getByRole('button', { name: 'Move option actions' })
		.last()
		.press('Enter')
	await page.getByRole('menuitem', { name: 'Move option up' }).press('Enter')
	await expect(
		status(question, 'Dog & "Fox" moved to position 1 of 2'),
	).toBeAttached()
	await page.keyboard.press('Escape')

	await question
		.getByRole('button', { name: 'Remove from ranking' })
		.first()
		.press('Enter')
	await expect(
		status(question, 'Dog & "Fox" removed from the ranking'),
	).toBeAttached()
})

test('Uploading and deleting a file is announced', async ({ page }) => {
	const { form } = await createForm(page, [['file', 'Your photo']])
	await page.goto(`apps/forms/${form.hash}/submit`)
	const question = page.getByRole('listitem', { name: 'Question number 1' })

	let finishUpload = () => {}
	const uploadAllowed = new Promise<void>((resolve) => {
		finishUpload = resolve
	})
	await page.route('**/submissions/files/**', async (route) => {
		await uploadAllowed
		await route.continue()
	})
	await question.locator('input[type=file]').setInputFiles({
		name: 'tree & pond.txt',
		mimeType: 'text/plain',
		buffer: Buffer.from('A tree'),
	})
	await expect(status(question, 'Uploading …')).toBeAttached()
	finishUpload()
	await expect(status(question, 'tree & pond.txt uploaded')).toBeAttached()

	await question.getByText('tree & pond.txt', { exact: true }).hover()
	await question.getByRole('button', { name: 'Delete' }).click()
	await expect(status(question, 'tree & pond.txt deleted')).toBeAttached()
})

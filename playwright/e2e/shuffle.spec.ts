/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Page } from '@playwright/test'
import type { FormsQuestion } from '../../src/types/Entities.d.ts'

import { expect, mergeTests } from '@playwright/test'
import {
	getShuffleJumpWarning,
	getShuffleParts,
	seededRandom,
	shuffleArray,
	shuffleQuestions,
} from '../../src/utils/Shuffle.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, submitTest)

const SEED = 4242

/**
 * A question for the helpers
 *
 * @param id the id
 * @param type the type
 * @param extraSettings the extra settings
 */
function element(
	id: number,
	type = 'short',
	extraSettings: FormsQuestion['extraSettings'] = {},
): FormsQuestion {
	return { id, type, extraSettings } as FormsQuestion
}

/**
 * The ids of the questions
 *
 * @param questions the questions
 */
function ids(questions: Array<{ id: number }>): number[] {
	return questions.map(({ id }) => id)
}

/**
 * Create a form with the given questions and shuffling on
 *
 * @param request the request context of the page
 * @param questions the type and title of each question, in their order
 */
async function createShuffledForm(
	request: APIRequestContext,
	questions: Array<{ type: string; text: string }>,
) {
	const form = await api(request, 'POST', '/forms')
	await api(request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Shuffled form', shuffleQuestions: true },
	})
	const created: Array<{ id: number }> = []
	for (const question of questions) {
		created.push(
			await api(request, 'POST', `/forms/${form.id}/questions`, question),
		)
	}
	return { form, questions: created }
}

/**
 * The titles of the questions, content blocks and sections on the submit page, in their order
 *
 * @param page the page
 */
async function getShownTitles(page: Page): Promise<string[]> {
	return page.locator('form > ul > li').locator('h3, h4').allTextContents()
}

test.describe('Shuffle helpers', () => {
	test('shuffleArray keeps every item', () => {
		const shuffled = shuffleArray([1, 2, 3, 4, 5, 6], seededRandom(SEED))
		expect([...shuffled].sort()).toEqual([1, 2, 3, 4, 5, 6])
	})

	test('seededRandom repeats its sequence for the same seed', () => {
		const first = seededRandom(SEED)
		const second = seededRandom(SEED)
		const values = [first(), first(), first()]
		expect([second(), second(), second()]).toEqual(values)
		values.forEach((value) => {
			expect(value).toBeGreaterThanOrEqual(0)
			expect(value).toBeLessThan(1)
		})
	})

	test('Sections keep their order and questions stay in their section', () => {
		const questions = [
			element(1, 'section'),
			element(2),
			element(3),
			element(4),
			element(5, 'section'),
			element(6),
			element(7),
			element(8),
		]
		const shuffled = ids(shuffleQuestions(questions, seededRandom(SEED)))
		expect(shuffled[0]).toBe(1)
		expect(shuffled[4]).toBe(5)
		expect(shuffled.slice(1, 4).sort()).toEqual([2, 3, 4])
		expect(shuffled.slice(5).sort()).toEqual([6, 7, 8])
		expect(ids(shuffleQuestions(questions, seededRandom(SEED)))).toEqual(
			shuffled,
		)
	})

	test('The jump warning names the sections and the questions before the first section', () => {
		const end =
			'keep their order because of their jumps. Remove the jumps to shuffle them.'
		const jump = (id: number) => element(id, 'short', { next: 'submit' })
		expect(
			getShuffleJumpWarning(getShuffleParts([element(1), element(2)])),
		).toBe('')
		expect(getShuffleJumpWarning(getShuffleParts([jump(1), element(2)]))).toBe(
			'Shuffling is on, but the questions keep their order because the form has jumps. Remove the jumps to shuffle them.',
		)
		expect(
			getShuffleJumpWarning(
				getShuffleParts([
					jump(1),
					element(2),
					element(3, 'section'),
					jump(4),
					element(5),
					element(6, 'section'),
					element(7),
					element(8),
					element(9, 'section'),
					jump(10),
					element(11),
				]),
			),
		).toBe(
			`Shuffling is on, but the questions before the first section and in sections 1 and 3 ${end}`,
		)
		expect(
			getShuffleJumpWarning(
				getShuffleParts([
					jump(1),
					element(2),
					element(3, 'section'),
					element(4),
				]),
			),
		).toBe(`Shuffling is on, but the questions before the first section ${end}`)
		expect(
			getShuffleJumpWarning(
				getShuffleParts([element(1, 'section'), jump(2), element(3)]),
			),
		).toBe(
			'Shuffling is on, but the questions in section 1 keep their order because of its jumps. Remove the jumps to shuffle them.',
		)
		expect(
			getShuffleJumpWarning(
				getShuffleParts([
					element(1, 'section'),
					jump(2),
					element(3, 'section'),
					element(4),
					element(5),
				]),
			),
		).toBe('')
	})

	test('A jump keeps the order of its section, the section jump does not', () => {
		const questions = [
			element(1, 'section', { next: 5 }),
			element(2),
			element(3, 'short', { next: 4 }),
			element(4),
			element(5, 'section'),
			element(6, 'content', { next: 'submit' }),
			element(7),
			element(8),
			element(9, 'section'),
			element(10, 'dropdown', { goTo: [{ optionId: 1, target: 'submit' }] }),
			element(11),
		]
		expect(getShuffleParts(questions)).toEqual([
			{
				sectionId: 1,
				sectionNumber: 1,
				shuffled: false,
				blocked: true,
				jumps: true,
			},
			{
				sectionId: 5,
				sectionNumber: 2,
				shuffled: false,
				blocked: true,
				jumps: true,
			},
			{
				sectionId: 9,
				sectionNumber: 3,
				shuffled: false,
				blocked: true,
				jumps: true,
			},
		])
		expect(ids(shuffleQuestions(questions, seededRandom(SEED)))).toEqual(
			ids(questions),
		)
		expect(
			getShuffleParts([
				element(1, 'section', { next: 'submit' }),
				element(2),
				element(3),
			]),
		).toEqual([
			{
				sectionId: 1,
				sectionNumber: 1,
				shuffled: true,
				blocked: false,
				jumps: false,
			},
		])
	})

	test('Content blocks at the edges stay, between questions they keep the order', () => {
		const edges = [
			element(1, 'content'),
			element(2, 'content'),
			element(3),
			element(4),
			element(5),
			element(6, 'content'),
		]
		const shuffled = ids(shuffleQuestions(edges, seededRandom(SEED)))
		expect(shuffled.slice(0, 2)).toEqual([1, 2])
		expect(shuffled[5]).toBe(6)
		expect(shuffled.slice(2, 5).sort()).toEqual([3, 4, 5])
		expect(getShuffleParts(edges)).toEqual([
			{
				sectionId: null,
				sectionNumber: null,
				shuffled: true,
				blocked: false,
				jumps: false,
			},
		])

		const between = [element(1), element(2, 'content'), element(3)]
		expect(getShuffleParts(between)[0]).toMatchObject({
			shuffled: false,
			blocked: true,
			jumps: false,
		})
		expect(ids(shuffleQuestions(between, seededRandom(SEED)))).toEqual([1, 2, 3])
	})

	test('A part with fewer than two questions is neither shuffled nor kept in order', () => {
		const parts = getShuffleParts([
			element(1, 'content'),
			element(2, 'section'),
			element(3, 'section'),
			element(4),
			element(5, 'section'),
			element(6, 'content'),
			element(7),
			element(8, 'content'),
			element(9, 'section'),
			element(10, 'short', { next: 'submit' }),
		])
		expect(
			parts.map(({ shuffled, blocked, jumps }) => ({
				shuffled,
				blocked,
				jumps,
			})),
		).toEqual([
			{ shuffled: false, blocked: false, jumps: false },
			{ shuffled: false, blocked: false, jumps: false },
			{ shuffled: false, blocked: false, jumps: false },
			{ shuffled: false, blocked: false, jumps: false },
			{ shuffled: false, blocked: false, jumps: false },
		])
	})
})

test.describe('Shuffled question order', () => {
	test('Respondents get the questions in the seeded order, also after a reload, and can submit', async ({
		page,
		submitView,
	}) => {
		const { form } = await createShuffledForm(page.request, [
			{ type: 'content', text: 'Welcome' },
			{ type: 'short', text: 'One' },
			{ type: 'short', text: 'Two' },
			{ type: 'short', text: 'Three' },
			{ type: 'short', text: 'Four' },
			{ type: 'short', text: 'Five' },
			{ type: 'content', text: 'Goodbye' },
		])
		const stored = await api(page.request, 'GET', `/forms/${form.id}`)
		const expected = shuffleQuestions(
			stored.questions as FormsQuestion[],
			seededRandom(SEED),
		).map(({ text }) => text)
		expect(expected).not.toEqual(
			stored.questions.map(({ text }: { text: string }) => text),
		)

		await page.addInitScript(
			([key, seed]) => {
				if (localStorage.getItem(key) === null) {
					localStorage.setItem(key, seed)
				}
			},
			[`nextcloud_forms_${form.hash}_shuffle`, String(SEED)],
		)
		await page.goto(`apps/forms/${form.hash}/submit`)
		await expect.poll(() => getShownTitles(page)).toEqual(expected)

		await page.reload()
		await expect.poll(() => getShownTitles(page)).toEqual(expected)

		for (const title of ['One', 'Two', 'Three', 'Four', 'Five']) {
			await submitView.fillText(title, `Answer ${title}`)
		}
		await submitView.submitButton.click()
		await expect(submitView.successMessage).toBeVisible()
		const nextSeed = await page.evaluate(
			(key) => localStorage.getItem(key),
			`nextcloud_forms_${form.hash}_shuffle`,
		)
		expect(nextSeed).toMatch(/^\d+$/)
		expect(nextSeed).not.toBe(String(SEED))
	})

	test('A new respondent gets an order and keeps it across reloads', async ({
		page,
	}) => {
		const { form } = await createShuffledForm(page.request, [
			{ type: 'short', text: 'One' },
			{ type: 'short', text: 'Two' },
			{ type: 'short', text: 'Three' },
		])
		await page.goto(`apps/forms/${form.hash}/submit`)
		await expect.poll(async () => (await getShownTitles(page)).length).toBe(3)
		const first = await getShownTitles(page)
		const seed = await page.evaluate(
			(key) => localStorage.getItem(key),
			`nextcloud_forms_${form.hash}_shuffle`,
		)
		expect(seed).toMatch(/^\d+$/)

		await page.reload()
		await expect.poll(() => getShownTitles(page)).toEqual(first)
	})

	test('Clearing the form keeps the order', async ({ page, submitView }) => {
		const { form } = await createShuffledForm(page.request, [
			{ type: 'short', text: 'One' },
			{ type: 'short', text: 'Two' },
			{ type: 'short', text: 'Three' },
			{ type: 'short', text: 'Four' },
			{ type: 'short', text: 'Five' },
		])
		await page.goto(`apps/forms/${form.hash}/submit`)
		await expect.poll(async () => (await getShownTitles(page)).length).toBe(5)
		const first = await getShownTitles(page)

		await submitView.fillText(first[0], 'An answer')
		await submitView.clearForm()

		await expect(
			submitView.getQuestion(first[0]).getByRole('textbox'),
		).toHaveValue('')
		expect(await getShownTitles(page)).toEqual(first)
	})

	test('A respondent without login keeps the order for the browser tab only', async ({
		page,
		browser,
		baseURL,
	}) => {
		const { form } = await createShuffledForm(page.request, [
			{ type: 'short', text: 'One' },
			{ type: 'short', text: 'Two' },
			{ type: 'short', text: 'Three' },
		])
		const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
			permissions: ['submit'],
		})
		const context = await browser.newContext({ baseURL })
		const anonymous = await context.newPage()
		await anonymous.goto(`apps/forms/s/${share.shareWith}`)
		await expect
			.poll(async () => (await getShownTitles(anonymous)).length)
			.toBe(3)
		const first = await getShownTitles(anonymous)
		const key = `nextcloud_forms_${share.shareWith}_shuffle`
		expect(
			await anonymous.evaluate((k) => sessionStorage.getItem(k), key),
		).toMatch(/^\d+$/)
		expect(
			await anonymous.evaluate((k) => localStorage.getItem(k), key),
		).toBeNull()

		await anonymous.reload()
		await expect.poll(() => getShownTitles(anonymous)).toEqual(first)
		await context.close()
	})
})

test.describe('Shuffle in the editor', () => {
	/**
	 * Create a form with shuffling on and two sections: "Pets" with a radio question "Do you have a pet?" (Yes, No) and a short question "Name", "More" with the short questions "Color" and "Size"
	 *
	 * @param request the request context of the page
	 */
	async function createSectionForm(request: APIRequestContext) {
		const { form, questions } = await createShuffledForm(request, [
			{ type: 'section', text: 'Pets' },
			{ type: 'multiple_unique', text: 'Do you have a pet?' },
			{ type: 'short', text: 'Name' },
			{ type: 'section', text: 'More' },
			{ type: 'short', text: 'Color' },
			{ type: 'short', text: 'Size' },
		])
		await api(
			request,
			'POST',
			`/forms/${form.id}/questions/${questions[1].id}/options`,
			{ optionTexts: ['Yes', 'No'] },
		)
		return form
	}

	test('Shuffled sections are marked, and losing or regaining shuffling is announced', async ({
		page,
	}) => {
		const form = await createSectionForm(page.request)
		await page.goto(`apps/forms/${form.hash}/edit`)

		const marker = { name: 'Questions in this section are shuffled' }
		const firstSection = page.getByRole('listitem', {
			name: 'Section number 1',
		})
		const secondSection = page.getByRole('listitem', {
			name: 'Section number 2',
		})
		await expect(firstSection.getByRole('img', marker)).toBeVisible()
		await expect(secondSection.getByRole('img', marker)).toBeVisible()

		const question = page.getByRole('listitem', { name: 'Question number 1' })
		await question.getByRole('button', { name: 'Actions', exact: true }).click()
		await page
			.getByRole('checkbox', { name: 'Go to based on answer' })
			.click({ force: true })
		await page.keyboard.press('Escape')
		await question.getByRole('combobox', { name: 'After "No" go to' }).click()
		await page
			.getByRole('option')
			.filter({ hasText: 'Question 2: Name' })
			.click()

		await expect(firstSection.getByRole('img', marker)).toHaveCount(0)
		await expect(secondSection.getByRole('img', marker)).toBeVisible()
		await expect(
			page.getByText('Questions in section 1 are no longer shuffled.'),
		).toBeAttached()

		await question.getByRole('button', { name: 'Actions', exact: true }).click()
		await page
			.getByRole('checkbox', { name: 'Go to based on answer' })
			.click({ force: true })
		await page.getByRole('button', { name: 'Remove jumps' }).click()

		await expect(firstSection.getByRole('img', marker)).toBeVisible()
		await expect(
			page.getByText('Questions in section 1 are shuffled again.'),
		).toBeAttached()
	})

	test('A section with nothing to shuffle is not marked as shuffled', async ({
		page,
	}) => {
		const { form } = await createShuffledForm(page.request, [
			{ type: 'section', text: 'Pets' },
			{ type: 'short', text: 'Name' },
			{ type: 'short', text: 'Color' },
			{ type: 'section', text: 'Single' },
			{ type: 'short', text: 'Size' },
			{ type: 'section', text: 'Empty' },
		])
		await page.goto(`apps/forms/${form.hash}/edit`)

		const marker = { name: 'Questions in this section are shuffled' }
		const section = (number: number) =>
			page.getByRole('listitem', { name: `Section number ${number}` })
		await expect(section(1).getByRole('img', marker)).toBeVisible()
		await expect(section(2).getByRole('img', marker)).toHaveCount(0)
		await expect(section(3).getByRole('img', marker)).toHaveCount(0)
	})

	test('Losing or regaining shuffling is announced in a form without sections', async ({
		page,
	}) => {
		const { form, questions } = await createShuffledForm(page.request, [
			{ type: 'multiple_unique', text: 'Do you have a pet?' },
			{ type: 'short', text: 'Name' },
			{ type: 'short', text: 'Color' },
		])
		await api(
			page.request,
			'POST',
			`/forms/${form.id}/questions/${questions[0].id}/options`,
			{ optionTexts: ['Yes', 'No'] },
		)
		await page.goto(`apps/forms/${form.hash}/edit`)

		const question = page.getByRole('listitem', { name: 'Question number 1' })
		await question.getByRole('button', { name: 'Actions', exact: true }).click()
		await page
			.getByRole('checkbox', { name: 'Go to based on answer' })
			.click({ force: true })
		await page.keyboard.press('Escape')
		await question.getByRole('combobox', { name: 'After "No" go to' }).click()
		await page
			.getByRole('option')
			.filter({ hasText: 'Question 3: Color' })
			.click()
		await expect(
			page.getByText('Questions are no longer shuffled.'),
		).toBeAttached()

		await question.getByRole('button', { name: 'Actions', exact: true }).click()
		await page
			.getByRole('checkbox', { name: 'Go to based on answer' })
			.click({ force: true })
		await page.getByRole('button', { name: 'Remove jumps' }).click()
		await expect(page.getByText('Questions are shuffled again.')).toBeAttached()
	})

	test('Jumps that keep questions in their order are warned about in the editor and the settings, live', async ({
		page,
	}) => {
		const form = await createSectionForm(page.request)
		await page.goto(`apps/forms/${form.hash}/edit`)
		await page.getByRole('button', { name: /Share/ }).click()
		await page.getByRole('tab', { name: /Settings/ }).click()

		const warning = page.getByText(
			'Shuffling is on, but the questions in section 1 keep their order because of its jumps. Remove the jumps to shuffle them.',
		)
		await expect(page.getByText(/^Shuffling is on, but/)).toHaveCount(0)

		const question = page.getByRole('listitem', { name: 'Question number 1' })
		await question.getByRole('button', { name: 'Actions', exact: true }).click()
		await page
			.getByRole('checkbox', { name: 'Go to based on answer' })
			.click({ force: true })
		await page.keyboard.press('Escape')
		await question.getByRole('combobox', { name: 'After "No" go to' }).click()
		await page
			.getByRole('option')
			.filter({ hasText: 'Question 2: Name' })
			.click()
		await expect(warning).toHaveCount(2)

		await question.getByRole('button', { name: 'Actions', exact: true }).click()
		await page
			.getByRole('checkbox', { name: 'Go to based on answer' })
			.click({ force: true })
		await page.getByRole('button', { name: 'Remove jumps' }).click()
		await expect(warning).toHaveCount(0)
	})

	test('A form without sections is warned about its jumps until shuffling is turned off', async ({
		page,
	}) => {
		const { form, questions } = await createShuffledForm(page.request, [
			{ type: 'short', text: 'First' },
			{ type: 'short', text: 'Second' },
			{ type: 'short', text: 'Third' },
		])
		await api(
			page.request,
			'PATCH',
			`/forms/${form.id}/questions/${questions[0].id}`,
			{ keyValuePairs: { extraSettings: { next: 'submit' } } },
		)
		await page.goto(`apps/forms/${form.hash}/edit`)
		await page.getByRole('button', { name: /Share/ }).click()
		await page.getByRole('tab', { name: /Settings/ }).click()

		const warning = page.getByText(
			'Shuffling is on, but the questions keep their order because the form has jumps. Remove the jumps to shuffle them.',
		)
		await expect(warning).toHaveCount(2)

		await page
			.getByRole('switch', { name: 'Shuffle question order' })
			.click({ force: true })
		await expect(warning).toHaveCount(0)
	})

	test('The setting explains which sections keep their order and turning it off is not announced', async ({
		page,
	}) => {
		const form = await createSectionForm(page.request)
		await page.goto(`apps/forms/${form.hash}/edit`)
		await page.getByRole('button', { name: /Share/ }).click()
		await page.getByRole('tab', { name: /Settings/ }).click()

		const toggle = page.getByRole('switch', { name: 'Shuffle question order' })
		await expect(toggle).toBeChecked()
		await expect(toggle).toHaveAccessibleDescription(
			'Each respondent gets the questions in a random order. Sections keep their order, and content blocks at the beginning or end of a section stay in place.',
		)

		await toggle.click({ force: true })
		await expect(toggle).not.toBeChecked()
		await expect(
			page.getByRole('img', {
				name: 'Questions in this section are shuffled',
			}),
		).toHaveCount(0)
		await expect(page.getByText(/are no longer shuffled/)).toHaveCount(0)
	})

	test('Switching to another form in the editor announces nothing', async ({
		page,
	}) => {
		const shuffled = await createShuffledForm(page.request, [
			{ type: 'short', text: 'First' },
			{ type: 'short', text: 'Second' },
		])
		const jumped = await createShuffledForm(page.request, [
			{ type: 'short', text: 'First' },
			{ type: 'short', text: 'Second' },
		])
		await api(page.request, 'PATCH', `/forms/${jumped.form.id}`, {
			keyValuePairs: { title: 'Jumped form' },
		})
		await api(
			page.request,
			'PATCH',
			`/forms/${jumped.form.id}/questions/${jumped.questions[0].id}`,
			{ keyValuePairs: { extraSettings: { next: 'submit' } } },
		)
		const editForm = async (name: string) => {
			const item = page
				.getByRole('navigation', { name: 'Forms navigation' })
				.getByRole('listitem')
				.filter({ has: page.getByRole('link', { name }) })
			await item.hover()
			await item.getByRole('button', { name: 'Form actions' }).click()
			await page.getByRole('menuitem', { name: 'Edit form' }).click()
		}
		const editor = page.locator('#app-content-vue')
		await page.goto(`apps/forms/${jumped.form.hash}/edit`)
		await expect(editor.getByText(/^Shuffling is on, but/)).toBeVisible()

		await editForm('Shuffled form')
		await expect(page).toHaveURL(new RegExp(`${shuffled.form.hash}/edit`))
		await expect(page.getByText(/^Shuffling is on, but/)).toHaveCount(0)
		await editForm('Jumped form')
		await expect(page).toHaveURL(new RegExp(`${jumped.form.hash}/edit`))
		await expect(editor.getByText(/^Shuffling is on, but/)).toBeVisible()
		await expect(
			page.getByText(/shuffled again|no longer shuffled/),
		).toHaveCount(0)
	})
})

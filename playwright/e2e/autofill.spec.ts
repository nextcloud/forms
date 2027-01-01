/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { api, waitForApiResponse } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, submitTest)

test('Short answers tell browsers what to fill in, on the public page too', async ({
	page,
	submitView,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const questions: [string, Record<string, string>, string | null][] = [
		['Comment', {}, null],
		['E-mail', { validationType: 'email' }, 'email'],
		['Phone', { validationType: 'phone' }, 'tel'],
		['First name', { autocomplete: 'given-name' }, 'given-name'],
		[
			'E-mail of your child',
			{ validationType: 'email', autocomplete: 'off' },
			'off',
		],
	]
	for (const [text, extraSettings] of questions) {
		const question = await api(
			page.request,
			'POST',
			`/forms/${form.id}/questions`,
			{ type: 'short', text },
		)
		await api(
			page.request,
			'PATCH',
			`/forms/${form.id}/questions/${question.id}`,
			{ keyValuePairs: { extraSettings } },
		)
	}
	const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 3,
	})

	for (const url of [
		`apps/forms/${form.hash}/submit`,
		`apps/forms/s/${share.shareWith}`,
	]) {
		await page.goto(url)
		for (const [text, , autocomplete] of questions) {
			const field = submitView
				.getQuestion(text)
				.getByRole('textbox', { name: text, exact: true })
			await expect(field).toBeVisible()
			expect(await field.getAttribute('autocomplete')).toBe(autocomplete)
		}
	}
})

test('The autofill setting of a short answer is saved and can be reset', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const { id } = await api(page.request, 'POST', `/forms/${form.id}/questions`, {
		type: 'short',
		text: 'Your name',
	})
	const load = () => api(page.request, 'GET', `/forms/${form.id}/questions/${id}`)
	await page.setViewportSize({ width: 320, height: 800 })
	await page.goto(`apps/forms/${form.hash}/edit`)

	await page
		.getByRole('listitem', { name: 'Question number 1' })
		.getByRole('button', { name: 'Actions', exact: true })
		.click()
	const setting = page.getByRole('combobox', { name: 'Autofill' })
	const choose = async (name: string) => {
		const saved = waitForApiResponse(page, 'PATCH')
		await setting.click()
		await page.getByRole('option', { name, exact: true }).click()
		await saved
	}

	await choose('Country')
	expect((await load()).extraSettings).toEqual({ autocomplete: 'country-name' })
	await choose('Automatic')
	expect((await load()).extraSettings).toEqual({})
})

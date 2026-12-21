/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, submitTest)

/**
 * Create a form with the sections "Start" (radio question "Do you have a pet?": Yes, No), "About the pet" (short question "Which pet?") and "End" (short question "Comments"); "No" jumps to "End"
 *
 * @param request the request context of the page
 * @param showProgressBar whether the form shows the progress bar
 */
async function createProgressForm(
	request: APIRequestContext,
	showProgressBar: boolean,
) {
	const form = await api(request, 'POST', '/forms')
	await api(request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Progress form', showProgressBar },
	})
	await api(request, 'POST', `/forms/${form.id}/questions`, {
		type: 'section',
		text: 'Start',
	})
	const pet = await api(request, 'POST', `/forms/${form.id}/questions`, {
		type: 'multiple_unique',
		text: 'Do you have a pet?',
	})
	const options = await api(
		request,
		'POST',
		`/forms/${form.id}/questions/${pet.id}/options`,
		{ optionTexts: ['Yes', 'No'] },
	)
	await api(request, 'POST', `/forms/${form.id}/questions`, {
		type: 'section',
		text: 'About the pet',
	})
	await api(request, 'POST', `/forms/${form.id}/questions`, {
		type: 'short',
		text: 'Which pet?',
	})
	const end = await api(request, 'POST', `/forms/${form.id}/questions`, {
		type: 'section',
		text: 'End',
	})
	await api(request, 'POST', `/forms/${form.id}/questions`, {
		type: 'short',
		text: 'Comments',
	})
	await api(request, 'PATCH', `/forms/${form.id}/questions/${pet.id}`, {
		keyValuePairs: {
			extraSettings: {
				goTo: [
					{ option: options[1].correlationId, target: end.correlationId },
				],
			},
		},
	})
	return form
}

/**
 * Open the Settings tab of the sidebar in the editor of a form
 *
 * @param page the page
 * @param hash the hash of the form
 */
async function openSettings(page: Page, hash: string) {
	await page.goto(`apps/forms/${hash}/edit`)
	await page.getByRole('button', { name: /Share/ }).click()
	await page.getByRole('tab', { name: /Settings/ }).click()
	await expect(page.getByRole('radio', { name: 'Open' })).toBeChecked()
}

test.describe('Progress bar', () => {
	test('The setting is offered only once the form has sections', async ({
		page,
	}) => {
		const form = await api(page.request, 'POST', '/forms')
		await api(page.request, 'POST', `/forms/${form.id}/questions`, {
			type: 'short',
			text: 'Name',
		})
		await openSettings(page, form.hash)
		await expect(
			page.getByRole('switch', { name: 'Show progress bar' }),
		).toHaveCount(0)

		await api(page.request, 'POST', `/forms/${form.id}/questions`, {
			type: 'section',
			text: '',
			position: 1,
		})
		await api(page.request, 'POST', `/forms/${form.id}/questions`, {
			type: 'section',
			text: 'More',
		})
		await api(page.request, 'POST', `/forms/${form.id}/questions`, {
			type: 'short',
			text: 'Age',
		})
		await openSettings(page, form.hash)
		const toggle = page.getByRole('switch', { name: 'Show progress bar' })
		await expect(toggle).not.toBeChecked()

		const saved = page.waitForResponse(
			(response) =>
				response.request().method() === 'PATCH'
				&& response.url().includes(`/forms/${form.id}`),
		)
		await toggle.click({ force: true })
		await saved
		await expect(toggle).toBeChecked()
		const stored = await api(page.request, 'GET', `/forms/${form.id}`)
		expect(stored.showProgressBar).toBe(true)
	})

	test('The bar counts the pages of the current path', async ({
		page,
		submitView,
	}) => {
		const form = await createProgressForm(page.request, true)
		await page.goto(`apps/forms/${form.hash}/submit`)

		const progress = page.getByRole('progressbar', { name: 'Page 1 of 3' })
		await expect(progress).toBeVisible()
		await expect(progress).toHaveAttribute('value', '33')

		await submitView.checkRadio('Do you have a pet?', 'No')
		await expect(
			page.getByRole('progressbar', { name: 'Page 1 of 2' }),
		).toHaveAttribute('value', '50')

		await submitView.checkRadio('Do you have a pet?', 'Yes')
		await submitView.nextButton.click()
		await expect(
			page.getByRole('progressbar', { name: 'Page 2 of 3' }),
		).toBeVisible()
		await submitView.nextButton.click()
		await expect(
			page.getByRole('progressbar', { name: 'Page 3 of 3' }),
		).toHaveAttribute('value', '100')
	})

	test('The bar stays hidden while the setting is off', async ({
		page,
		submitView,
	}) => {
		const form = await createProgressForm(page.request, false)
		await page.goto(`apps/forms/${form.hash}/submit`)

		await expect(submitView.getQuestion('Do you have a pet?')).toBeVisible()
		await expect(page.getByRole('progressbar')).toHaveCount(0)
	})
})

/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as resultsTest } from '../support/fixtures/results.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, resultsTest)

/**
 * Get the response with an answer.
 *
 * @param page the page
 * @param answer the text of the answer
 */
function response(page: Page, answer: string): Locator {
	return page.locator('.submission').filter({ hasText: answer })
}

/**
 * Open the dialog to delete a response with the keyboard.
 *
 * @param page the page
 * @param answer the text of an answer of the response
 */
async function askToDelete(page: Page, answer: string): Promise<Locator> {
	await response(page, answer)
		.getByRole('button', { name: 'Actions' })
		.press('Enter')
	await page.getByRole('menuitem', { name: 'Delete this response' }).press('Enter')
	const dialog = page.getByRole('dialog', { name: 'Delete response' })
	await expect(dialog).toBeVisible()
	await expect(page.getByRole('menu')).toBeHidden()
	return dialog
}

test.beforeEach(async ({ page }) => {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Park survey', submitMultiple: true },
	})
	const question = await api(page.request, 'POST', `/forms/${form.id}/questions`, {
		type: 'short',
		text: 'Your name',
	})
	for (const answer of ['Alice', 'Bob', 'Carol']) {
		await api(page.request, 'POST', `/forms/${form.id}/submissions`, {
			answers: { [question.id]: [answer] },
		})
	}
	await page.goto(`apps/forms/${form.hash}/results/responses`)
	await expect(page.locator('.submission')).toHaveCount(3)
})

test('Deleting a response has to be confirmed', async ({ page }) => {
	const dialog = await askToDelete(page, 'Bob')
	const name = await response(page, 'Bob').locator('h3').textContent()
	await expect(dialog).toContainText(name!.trim())

	await dialog.getByRole('button', { name: 'Cancel' }).click()
	await expect(dialog).toBeHidden()
	await expect(page.locator('.submission')).toHaveCount(3)
	await expect(
		response(page, 'Bob').getByRole('button', { name: 'Actions' }),
	).toBeFocused()
	await expect(page.getByRole('menuitem')).toHaveCount(0)
})

test('The focus moves on after deleting a response', async ({
	page,
	resultsView,
}) => {
	const answers = await page.locator('.submission').allTextContents()
	const order = ['Alice', 'Bob', 'Carol'].sort(
		(a, b) =>
			answers.findIndex((text) => text.includes(a))
			- answers.findIndex((text) => text.includes(b)),
	)
	const confirm = async (answer: string) => {
		const dialog = await askToDelete(page, answer)
		await dialog.getByRole('button', { name: 'Delete response' }).press('Enter')
		await expect(response(page, answer)).toHaveCount(0)
	}

	await confirm(order[1])
	await expect(response(page, order[2]).locator('h3')).toBeFocused()
	await expect(page.getByText('2 responses', { exact: true })).toBeVisible()

	await confirm(order[2])
	await expect(response(page, order[0]).locator('h3')).toBeFocused()

	await confirm(order[0])
	await expect(resultsView.noResponsesMessage).toBeVisible()
	await expect(page.getByRole('heading', { name: 'Park survey' })).toBeFocused()
})

test('Deleting all responses has to be confirmed', async ({ page, resultsView }) => {
	const dialog = page.getByRole('dialog', { name: 'Delete responses' })
	const ask = async () => {
		await page
			.locator('.response-actions')
			.getByRole('button', { name: 'Options' })
			.press('Enter')
		await page
			.getByRole('menuitem', { name: 'Delete all responses' })
			.press('Enter')
		await expect(dialog).toBeVisible()
		await expect(page.getByRole('menu')).toBeHidden()
	}

	await ask()
	await dialog.getByRole('button', { name: 'Cancel' }).click()
	await expect(page.locator('.submission')).toHaveCount(3)
	await expect(
		page.locator('.response-actions').getByRole('button', { name: 'Options' }),
	).toBeFocused()
	await expect(page.getByRole('menuitem')).toHaveCount(0)

	await ask()
	await dialog.getByRole('button', { name: 'Delete responses' }).click()
	await expect(resultsView.noResponsesMessage).toBeVisible()
	await expect(page.getByRole('heading', { name: 'Park survey' })).toBeFocused()
})

test('Deleting a response moves the next one up from the following page', async ({
	page,
}) => {
	const loaded = page.waitForResponse(/\/submissions\?/)
	await page.reload()
	const { data } = (await (await loaded).json()).ocs
	let submissions = Array.from({ length: 21 }, (_, index) => ({
		...data.submissions[0],
		id: index + 1,
		userDisplayName: `Person ${index + 1}`,
	}))
	await page.route(/\/submissions(\/\d+)?(\?|$)/, async (route) => {
		const url = new URL(route.request().url())
		if (route.request().method() === 'DELETE') {
			const id = Number(url.pathname.split('/').pop())
			submissions = submissions.filter((submission) => submission.id !== id)
			await route.fulfill({ json: { ocs: { data: id } } })
			return
		}
		const offset = Number(url.searchParams.get('offset'))
		const limit = Number(url.searchParams.get('limit'))
		await route.fulfill({
			json: {
				ocs: {
					data: {
						...data,
						submissions: submissions.slice(offset, offset + limit),
						filteredSubmissionsCount: submissions.length,
					},
				},
			},
		})
	})
	await page.reload()
	const names = page.locator('.submission h3')
	await expect(names).toHaveCount(20)
	await expect(page.getByText('Person 21', { exact: true })).toHaveCount(0)

	const dialog = await askToDelete(page, 'Person 20')
	await dialog.getByRole('button', { name: 'Delete response' }).press('Enter')

	await expect(names).toHaveCount(20)
	await expect(names.last()).toHaveText('Person 21')
	await expect(names.last()).toBeFocused()
	await expect(page.getByText('20 responses', { exact: true })).toBeVisible()
})

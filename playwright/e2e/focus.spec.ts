/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect } from '@playwright/test'
import { test } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

/**
 * Create a form with a question
 *
 * @param page the current page
 */
async function createForm(page: Page) {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Park survey', submitMultiple: true },
	})
	const question = await api(page.request, 'POST', `/forms/${form.id}/questions`, {
		type: 'short',
		text: 'Your name',
	})
	return { form, question }
}

/**
 * Get the heading and the close button of the sidebar
 *
 * @param page the current page
 */
function getSidebar(page: Page) {
	const sidebar = page.getByRole('complementary')
	return {
		heading: sidebar.getByRole('heading', { name: 'Form settings' }),
		close: sidebar.getByRole('button', { name: 'Close sidebar' }),
	}
}

for (const view of ['edit', 'results/summary', 'submit']) {
	test(`"Share" moves the focus into the sidebar and back in ${view}`, async ({
		page,
	}) => {
		const { form } = await createForm(page)
		await page.goto(`apps/forms/${form.hash}/${view}`)
		const share = page
			.getByRole('toolbar')
			.getByRole('button', { name: 'Share', exact: true })
		const { heading, close } = getSidebar(page)
		await expect(
			page.getByRole('button', { name: 'Open sidebar' }),
		).toBeVisible()

		for (let round = 0; round < 2; round++) {
			await share.press('Enter')
			await expect(heading).toBeFocused()
			await expect(share).toBeHidden()

			await close.press('Enter')
			await expect(share).toBeFocused()
		}
	})
}

test('"Share" has the focus after closing the sidebar, whatever had it while the form loaded', async ({
	page,
}) => {
	const { form } = await createForm(page)
	let load = () => {}
	const loaded = new Promise<void>((resolve) => {
		load = resolve
	})
	await page.route(new RegExp(`/forms/${form.id}(\\?|$)`), async (route) => {
		await loaded
		await route.continue()
	})
	await page.goto(`apps/forms/${form.hash}/edit`)
	await page
		.getByRole('navigation')
		.getByRole('link', { name: 'Overview' })
		.focus()
	load()
	await expect(page.getByRole('button', { name: 'Open sidebar' })).toBeVisible()

	const share = page
		.getByRole('toolbar')
		.getByRole('button', { name: 'Share', exact: true })
	const { heading, close } = getSidebar(page)
	await share.press('Enter')
	await expect(heading).toBeFocused()
	await close.press('Enter')
	await expect(share).toBeFocused()
})

test('The button that opens the sidebar has the focus after closing it', async ({
	page,
}) => {
	const { form } = await createForm(page)
	await page.goto(`apps/forms/${form.hash}/edit`)
	const open = page.getByRole('button', { name: 'Open sidebar' })
	const { heading, close } = getSidebar(page)

	await open.press('Enter')
	await expect(heading).toBeFocused()

	await close.press('Enter')
	await expect(open).toBeFocused()
})

test('"Share form" in the menu of a form moves the focus into the sidebar', async ({
	page,
}) => {
	const { form } = await createForm(page)
	await page.goto(`apps/forms/${form.hash}/edit`)
	const { heading, close } = getSidebar(page)

	const item = page
		.getByRole('navigation')
		.getByRole('listitem')
		.filter({ hasText: 'Park survey' })
	const shareForm = page.getByRole('menuitem', { name: 'Share form' })
	await expect(page.getByRole('button', { name: 'Open sidebar' })).toBeVisible()
	await expect(async () => {
		await item.getByRole('link').focus()
		await item
			.getByRole('button', { name: 'Form actions' })
			.press('Enter', { timeout: 1000 })
		await expect(shareForm).toBeVisible({ timeout: 1000 })
	}).toPass()
	await shareForm.press('Enter')
	await expect(heading).toBeFocused()

	await close.press('Enter')
	await expect(page.getByRole('button', { name: 'Open sidebar' })).toBeFocused()
})

test('Another page of responses has the focus on its first response', async ({
	page,
}) => {
	const { form, question } = await createForm(page)
	for (const answer of ['Alice', 'Bob', 'Carol']) {
		await api(page.request, 'POST', `/forms/${form.id}/submissions`, {
			answers: { [question.id]: [answer] },
		})
	}
	await page.route('**/submissions?*', async (route) => {
		const url = new URL(route.request().url())
		const isFirstPage = url.searchParams.get('offset') === '0'
		url.searchParams.set('offset', '0')
		const response = await route.fetch({ url: url.href })
		const json = await response.json()
		const { data } = json.ocs
		if (!url.searchParams.get('query')) {
			data.submissions = isFirstPage
				? data.submissions.slice(0, 2)
				: data.submissions.slice(2)
			data.filteredSubmissionsCount = 22
		}
		await route.fulfill({ response, json })
	})
	await page.goto(`apps/forms/${form.hash}/results/responses`)
	const responses = page.locator('.submission')
	const firstHeading = responses.first().getByRole('heading', { level: 3 })
	await expect(responses).toHaveCount(2)
	await expect(firstHeading).not.toBeFocused()

	await page.getByRole('button', { name: 'Go to next page' }).press('Enter')
	await expect(responses).toHaveCount(1)
	await expect(firstHeading).toBeFocused()

	await page.getByRole('button', { name: 'Go to first page' }).press('Enter')
	await expect(responses).toHaveCount(2)
	await expect(firstHeading).toBeFocused()
	await expect(firstHeading).toBeInViewport()

	const search = page.getByRole('textbox', { name: 'Search' })
	await search.fill('Bob')
	await expect(responses).toHaveCount(1)
	await expect(search).toBeFocused()
})

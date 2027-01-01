/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { AxeBuilder } from '@axe-core/playwright'
import { expect } from '@playwright/test'
import { test } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

interface TestQuestion {
	type: string
	subtype?: string
	options?: Record<string, string[]>
	answer?: (optionIds: string[]) => string[]
}

/** High enough to show each view without scrolling, as the contrast of hidden text is not checked */
const viewport = { width: 1280, height: 8000 }

const QUESTIONS: TestQuestion[] = [
	{ type: 'section' },
	{ type: 'short', answer: () => ['Ada'] },
	{ type: 'long', answer: () => ['More benches'] },
	{
		type: 'multiple',
		options: { choice: ['Benches', 'Trees'] },
		answer: (ids) => ids,
	},
	{
		type: 'multiple_unique',
		options: { choice: ['Yes', 'No'] },
		answer: ([id]) => [id],
	},
	{
		type: 'dropdown',
		options: { choice: ['North', 'South'] },
		answer: ([id]) => [id],
	},
	{ type: 'date', answer: () => ['2027-01-01'] },
	{ type: 'time', answer: () => ['10:00'] },
	{ type: 'linearscale', answer: () => ['3'] },
	{ type: 'color', answer: () => ['#ff0000'] },
	{ type: 'file' },
	{
		type: 'ranking',
		options: { choice: ['Pond', 'Playground'] },
		answer: (ids) => ids,
	},
	{ type: 'datepoll', options: { choice: ['1800000000'] } },
	{
		type: 'grid',
		subtype: 'radio',
		options: { row: ['Paths'], column: ['Good', 'Bad'] },
	},
]

/**
 * Create a form with a question of each type and a response
 *
 * @param page the current page
 */
async function createForm(page: Page) {
	const { request } = page
	const form = await api(request, 'POST', '/forms')
	await api(request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Park survey', description: 'Tell us' },
	})
	const answers: Record<number, string[]> = {}
	for (const { type, subtype, options = {}, answer } of QUESTIONS) {
		const question = await api(request, 'POST', `/forms/${form.id}/questions`, {
			type,
			text: `Title of ${type}`,
			...(subtype && { subtype }),
		})
		const url = `/forms/${form.id}/questions/${question.id}`
		const optionIds: string[] = []
		for (const [optionType, optionTexts] of Object.entries(options)) {
			const created: { id: number }[] = await api(
				request,
				'POST',
				`${url}/options`,
				{ optionTexts, optionType },
			)
			optionIds.push(...created.map(({ id }) => String(id)))
		}
		await api(request, 'PATCH', url, {
			keyValuePairs: {
				description: 'Help',
				...(type === 'short' && { isRequired: true }),
			},
		})
		if (answer) {
			answers[question.id] = answer(optionIds)
		}
	}
	await api(request, 'POST', `/forms/${form.id}/submissions`, { answers })
	return form
}

/**
 * Check a page against the rules for WCAG 2.1 A and AA
 *
 * @param page the page
 * @param view the name of the view in the report
 */
async function checkPage(page: Page, view: string): Promise<void> {
	await test.step(view, async () => {
		const { violations } = await new AxeBuilder({ page })
			.setLegacyMode()
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze()
		expect
			.soft(
				violations.flatMap(({ id, help, nodes }) =>
					nodes.map(({ target }) => `${id}: ${help} (${target})`),
				),
				view,
			)
			.toEqual([])
	})
}

for (const colorScheme of ['light', 'dark'] as const) {
	test(`axe-core finds no barriers in the ${colorScheme} theme`, async ({
		page,
		browser,
	}) => {
		test.slow()
		const form = await createForm(page)
		await page.setViewportSize(viewport)
		await page.emulateMedia({ colorScheme, reducedMotion: 'reduce' })

		await page.goto('apps/forms')
		await expect(
			page.getByRole('main').getByRole('link', { name: 'Park survey' }),
		).toBeVisible()
		await checkPage(page, 'Overview')

		await page.goto(`apps/forms/${form.hash}/edit`)
		await expect(
			page.getByRole('listitem', { name: /^Question number/ }),
		).toHaveCount(QUESTIONS.length - 1)
		await checkPage(page, 'Editor')

		await page
			.getByRole('toolbar')
			.getByRole('button', { name: 'Share', exact: true })
			.click()
		await expect(page.getByText('Create public link')).toBeVisible()
		await checkPage(page, 'Sharing')

		await page.getByRole('tab', { name: 'Settings' }).click()
		await expect(page.getByRole('tabpanel', { name: 'Settings' })).toBeVisible()
		await checkPage(page, 'Settings')

		await page.goto(`apps/forms/${form.hash}/results/summary`)
		await expect(
			page.getByRole('heading', { name: 'Title of ranking' }),
		).toBeVisible()
		await checkPage(page, 'Summary')

		await page.goto(`apps/forms/${form.hash}/results/responses`)
		await expect(page.getByText('More benches')).toBeVisible()
		await checkPage(page, 'Responses')

		const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
		})
		const context = await browser.newContext({
			colorScheme,
			reducedMotion: 'reduce',
			viewport,
		})
		const publicPage = await context.newPage()
		await publicPage.goto(`apps/forms/s/${share.shareWith}`)
		await expect(
			publicPage.getByRole('heading', { name: 'Title of ranking' }),
		).toBeVisible()
		await checkPage(publicPage, 'Public form')

		await publicPage.getByRole('button', { name: 'Submit' }).click()
		await expect(
			publicPage.getByText('You must answer this question'),
		).toBeVisible()
		await checkPage(publicPage, 'Public form with an error')
		await context.close()
	})
}

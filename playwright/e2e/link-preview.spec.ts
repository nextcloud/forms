/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'
import { resolveReference, showReference } from '../support/reference.ts'

const test = mergeTests(randomUserTest)

const DAY = 24 * 60 * 60

/**
 * @param page the page of the owner
 * @param properties the properties of the form
 * @return the form and its internal link
 */
async function createForm(page: Page, properties: Record<string, unknown> = {}) {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: {
			title: 'Team offsite',
			description: 'Where do we **go**?',
			...properties,
		},
	})
	await page.goto('apps/forms')
	return {
		id: form.id,
		link: new URL(form.hash, page.url().replace(/\/?$/, '/')).href,
	}
}

test.describe('Link preview', () => {
	test('The owner can fill in and edit an open form', async ({ page }) => {
		const { link } = await createForm(page)
		const card = await showReference(page, (await resolveReference(page, link))!)

		await expect(
			card.getByRole('link', { name: 'Team offsite' }),
		).toHaveAttribute('href', link)
		await expect(card.getByText('Open for responses')).toBeVisible()
		await expect(card.getByText('0 responses')).toBeVisible()
		await expect(card.locator('strong', { hasText: 'go' })).toBeVisible()
		await expect(card.locator('.form-reference__buttons a')).toHaveText([
			'Fill in',
			'Edit',
		])
	})

	test('A preview is removed with the element around it', async ({ page }) => {
		const { link } = await createForm(page)
		const card = await showReference(page, (await resolveReference(page, link))!)
		await expect(card.locator('.form-reference')).toBeVisible()

		await page.evaluate(() =>
			window._vue_richtext_widgets.forms_form.onDestroy(document.body),
		)
		await expect(card.locator('.form-reference')).toHaveCount(0)
	})

	test('The linked view leads', async ({ page }) => {
		const { link } = await createForm(page)
		const card = await showReference(
			page,
			(await resolveReference(page, `${link}/results/summary`))!,
		)
		const buttons = card.locator('.form-reference__buttons a')
		await expect(buttons).toHaveText(['Results', 'Fill in'])
		await expect(buttons.first()).toHaveAttribute(
			'href',
			`${link}/results/summary`,
		)
	})

	test('The description takes two lines, whatever it contains', async ({
		page,
	}) => {
		const image =
			'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="300" height="900"/%3E'
		const { link } = await createForm(page, {
			description: `# ~~Old~~ date\n\nNew date\n\n\`\`\`\n${'line\n'.repeat(9)}\`\`\``,
			headerImage: { library: 'nextcloud-party.webp', alt: 'A party' },
		})
		const card = await showReference(page, (await resolveReference(page, link))!)
		await expect(card.getByRole('group', { name: 'Team offsite' })).toBeVisible()
		await expect(card.getByRole('img', { name: 'A party' })).toBeVisible()
		const description = card.locator('.form-reference__description')
		await expect(description.locator('del')).toHaveText('Old')
		const getLines = () =>
			description.evaluate(
				(element) =>
					element.clientHeight
					/ parseFloat(getComputedStyle(element).lineHeight),
			)

		expect(await getLines()).toBeLessThanOrEqual(2.1)
		const box = (await description.boundingBox())!
		const second = (await description
			.getByText('New date', { exact: true })
			.boundingBox())!
		expect(second.y + second.height).toBeLessThanOrEqual(box.y + box.height + 1)
		await description.evaluate((element, src) => {
			const img = document.createElement('img')
			img.src = src
			element.querySelector('p')!.replaceChildren(img)
			return img.decode()
		}, image)
		expect(
			await description.locator('img').evaluate((img) => img.clientHeight),
		).toBeLessThan(30)
		expect(await getLines()).toBeLessThanOrEqual(2.1)
	})

	test('A closed form cannot be filled in', async ({ page }) => {
		const { id, link } = await createForm(page)
		await api(page.request, 'PATCH', `/forms/${id}`, {
			keyValuePairs: { state: 1 },
		})
		const card = await showReference(page, (await resolveReference(page, link))!)
		await expect(card.getByText('Closed', { exact: true })).toBeVisible()
		await expect(card.locator('.form-reference__buttons a')).toHaveText([
			'Edit',
			'Results',
		])
	})

	test('The icon of a form without a header image is beside its title', async ({
		page,
	}) => {
		const { id, link } = await createForm(page)
		const getBoxes = async () => {
			const card = await showReference(
				page,
				(await resolveReference(page, link))!,
			)
			return {
				banner: (await card.locator('.form-preview').boundingBox())!,
				title: (await card
					.getByRole('link', { name: 'Team offsite' })
					.boundingBox())!,
			}
		}

		const icon = await getBoxes()
		expect(icon.banner.width).toBe(icon.banner.height)
		expect(icon.banner.y).toBeCloseTo(icon.title.y, 0)
		expect(icon.title.x).toBeGreaterThan(icon.banner.x + icon.banner.width)

		await api(page.request, 'PATCH', `/forms/${id}`, {
			keyValuePairs: {
				headerImage: { library: 'nextcloud-party.webp', alt: null },
			},
		})
		const image = await getBoxes()
		expect(image.title.y).toBeGreaterThan(image.banner.y + image.banner.height)
	})

	test('A long title is cut off after three lines', async ({ page }) => {
		await page.setViewportSize({ width: 390, height: 800 })
		const { link } = await createForm(page, {
			title: 'Team offsite '.repeat(18),
		})
		const card = await showReference(page, (await resolveReference(page, link))!)
		const title = await card
			.getByRole('link', { name: 'Team offsite' })
			.evaluate((element) => ({
				lines:
					element.clientHeight
					/ parseFloat(getComputedStyle(element).lineHeight),
				isCutOff: element.scrollHeight > element.clientHeight,
			}))

		expect(title.lines).toBeCloseTo(3, 1)
		expect(title.isCutOff).toBe(true)
	})

	test('A focused link in the cut off description is shown', async ({ page }) => {
		const { link } = await createForm(page, {
			description: `${'Where do we go? '.repeat(40)}[Map](https://example.org)`,
		})
		const card = await showReference(page, (await resolveReference(page, link))!)
		const description = card.locator('.form-reference__description')
		const isCutOff = () =>
			description.evaluate(
				(element) => element.scrollHeight > element.clientHeight,
			)

		expect(await isCutOff()).toBe(true)
		await card.getByRole('link', { name: 'Map' }).focus()
		expect(await isCutOff()).toBe(false)
	})

	test('A form closes in the preview once its closing date has passed', async ({
		page,
	}) => {
		const { link } = await createForm(page, {
			expires: Math.floor(Date.now() / 1000) + DAY,
		})
		const reference = (await resolveReference(page, link))!
		const card = await showReference(page, reference)
		await expect(card.getByText(/^Closes on /)).toBeVisible()

		reference.richObject.expires = Math.floor(Date.now() / 1000) - 1
		const later = await showReference(page, reference)
		await expect(later.getByText('Closed', { exact: true })).toBeVisible()
		await expect(later.getByRole('link', { name: 'Fill in' })).toHaveCount(0)
	})

	test('A public link has the same preview for its owner and for guests', async ({
		page,
		browser,
		baseURL,
	}) => {
		const { id, link } = await createForm(page)
		const share = await api(page.request, 'POST', `/forms/${id}/shares`, {
			shareType: 3,
			permissions: ['submit', 'results_summary'],
		})
		const publicLink = link.replace(/[^/]+$/, `s/${share.shareWith}`)
		const guest = await browser.newPage({ storageState: undefined, baseURL })
		const reference = await resolveReference(guest, publicLink, true)
		expect(await resolveReference(page, publicLink)).toEqual(reference)
		expect(await resolveReference(guest, link, true)).toBeNull()

		await guest.goto(`apps/forms/s/${share.shareWith}`)
		const card = await showReference(guest, reference!)
		await expect(card.locator('.form-reference__buttons a')).toHaveText([
			'Fill in',
			'See results',
		])
		await expect(card.getByText(/^\d+ responses?$/)).toHaveCount(0)
		await guest.close()
	})

	test('Other users only get a preview of a form shared with them', async ({
		page,
		browser,
		baseURL,
	}) => {
		const { id, link } = await createForm(page, {
			opens: Math.floor(Date.now() / 1000) + DAY,
		})
		const user = await createRandomUser()
		const other = await browser.newPage({ storageState: undefined, baseURL })
		await login(other.request, user)
		expect(await resolveReference(other, link)).toBeNull()

		await api(page.request, 'POST', `/forms/${id}/shares`, {
			shareType: 0,
			shareWith: user.userId,
			permissions: ['submit'],
		})
		const reference = (await resolveReference(other, link))!
		expect(reference.richObject.description).toBe('')
		await other.goto('apps/forms')
		const card = await showReference(other, reference)
		await expect(card.getByText(/^Opens on /)).toBeVisible()
		await expect(card.locator('.form-reference__buttons')).toHaveCount(0)
		await other.close()
	})
})

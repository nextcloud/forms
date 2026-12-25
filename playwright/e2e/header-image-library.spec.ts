/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest)

const ALT = 'Description for screen readers'
const PARTY_ALT = 'Balloons on a purple to pink gradient'

/**
 * Wait for the request that saves the header image.
 * Must be called BEFORE the action that triggers the request.
 *
 * @param page the current page
 */
function waitForHeaderImageSave(page: Page) {
	return page.waitForResponse(
		(response) =>
			response.request().method() === 'PATCH'
			&& (response.request().postData() ?? '').includes('headerImage'),
	)
}

test.describe('Header image library', () => {
	test('Is picked, described and replaced in the editor', async ({
		page,
		appNavigation,
		form,
	}) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Library image form')

		await page.getByRole('button', { name: 'Add header image' }).click()
		const dialog = page.getByRole('dialog', { name: 'Choose a header image' })
		const use = dialog.getByRole('button', { name: 'Use image' })
		const party = dialog.getByRole('button', { name: 'Party', exact: true })
		await expect(party).toHaveAttribute('aria-pressed', 'false')
		await expect(use).toBeDisabled()
		const preview = party.locator('img')
		await expect(preview).toHaveAttribute(
			'src',
			/\/apps\/forms\/header-images\/nextcloud-party\.webp\/preview$/,
		)
		await expect
			.poll(() =>
				preview.evaluate((img: HTMLImageElement) => img.naturalWidth),
			)
			.toBe(800)

		await party.click()
		await expect(party).toHaveAttribute('aria-pressed', 'true')
		const picked = waitForHeaderImageSave(page)
		await use.click()
		expect(
			(await picked).request().postDataJSON().keyValuePairs.headerImage,
		).toEqual({
			library: 'nextcloud-party.webp',
			alt: PARTY_ALT,
		})
		await expect(dialog).toHaveCount(0)
		await expect(page.getByRole('button', { name: 'Alt text' })).toBeFocused()
		const image = page.getByRole('img', { name: PARTY_ALT })
		await expect(image).toHaveAttribute(
			'src',
			/\/apps\/forms\/header-images\/nextcloud-party\.webp$/,
		)
		await expect
			.poll(() => image.evaluate((img: HTMLImageElement) => img.naturalWidth))
			.toBeGreaterThan(0)

		await page.getByRole('button', { name: 'Alt text' }).click()
		const altDialog = page.getByRole('dialog', { name: 'Alt text' })
		const altField = altDialog.getByRole('textbox', { name: ALT })
		await expect(altField).toHaveValue(PARTY_ALT)
		const described = waitForHeaderImageSave(page)
		await altField.fill('Our summer party')
		await altDialog.getByRole('button', { name: 'Save' }).click()
		expect(
			(await described).request().postDataJSON().keyValuePairs.headerImage,
		).toEqual({
			library: 'nextcloud-party.webp',
			alt: 'Our summer party',
		})
		await page.reload()
		await expect(
			page.getByRole('img', { name: 'Our summer party' }),
		).toBeVisible()

		await page.getByRole('button', { name: 'Change', exact: true }).click()
		await expect(party).toHaveAttribute('aria-pressed', 'true')
		await dialog.getByRole('button', { name: 'Nature', exact: true }).click()
		const replaced = waitForHeaderImageSave(page)
		await use.click()
		await replaced
		await expect(
			page.getByRole('img', { name: 'Trees on green hills under the sun' }),
		).toHaveAttribute('src', /\/header-images\/nextcloud-nature\.webp$/)

		const removed = waitForHeaderImageSave(page)
		await page.getByRole('button', { name: 'Remove header image' }).click()
		expect(
			(await removed).request().postDataJSON().keyValuePairs.headerImage,
		).toBeNull()
		await expect(page.getByRole('main').locator('header img')).toHaveCount(0)
	})

	test('Rejects an image the library does not have', async ({ page }) => {
		const form = await api(page.request, 'POST', '/forms')
		const response = await page.request.fetch(
			`../ocs/v2.php/apps/forms/api/v3/forms/${form.id}`,
			{
				method: 'PATCH',
				data: { keyValuePairs: { headerImage: { library: 'team.webp' } } },
				headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
			},
		)
		expect(response.status()).toBe(400)
	})
})

for (const view of ['s', 'embed'] as const) {
	test(`${view === 's' ? 'A public' : 'An embedded'} form shows its library image`, async ({
		page,
		browser,
		baseURL,
	}) => {
		const form = await api(page.request, 'POST', '/forms')
		await api(page.request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: {
				title: 'Library image form',
				headerImage: { library: 'nextcloud-party.webp', alt: 'Our party' },
			},
		})
		await api(page.request, 'POST', `/forms/${form.id}/questions`, {
			type: 'short',
			text: 'Your name',
		})
		const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
			permissions: ['submit', 'embed'],
		})

		const visitor = await browser.newPage({ storageState: undefined, baseURL })
		await visitor.goto(`apps/forms/${view}/${share.shareWith}`)
		const image = visitor.getByRole('img', { name: 'Our party' })
		await expect(image).toBeVisible()
		await expect
			.poll(() => image.evaluate((img: HTMLImageElement) => img.naturalWidth))
			.toBe(3200)
		await visitor.close()
	})
}

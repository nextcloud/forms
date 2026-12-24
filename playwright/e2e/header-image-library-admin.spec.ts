/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { User } from '@nextcloud/e2e-test-server'
import { login } from '@nextcloud/e2e-test-server/playwright'
import { test as base, expect } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'
import { createMedia } from '../support/media.ts'

const test = base.extend({
	page: async ({ browser, baseURL }, use) => {
		const page = await browser.newPage({ storageState: undefined, baseURL })
		await login(page.request, new User('admin', 'admin'))
		await use(page)
		await page.close()
	},
})

/**
 * @param request the request context of a logged in user
 * @return the images the picker offers
 */
async function pickerImages(request: Parameters<typeof api>[0]) {
	return (await api(request, 'GET', '/header-images')) as {
		name: string
		title: string
		alt: string
	}[]
}

/**
 * @param request the request context of a logged in user
 * @return the file names of the images the picker offers
 */
async function pickerNames(request: Parameters<typeof api>[0]) {
	return (await pickerImages(request)).map(({ name }) => name)
}

test('Admins upload, describe, hide and delete header images', async ({ page }) => {
	const title = `Team ${Math.random().toString(36).slice(2, 8)}`
	const name = `${title}.png`
	await page.goto('settings/admin/forms')
	const party = page.getByRole('switch', { name: 'Party', exact: true })
	const partyImage = page
		.getByRole('listitem')
		.filter({ has: party })
		.locator('img')
	await expect(party).toBeChecked()
	await expect(partyImage).toHaveCSS('filter', 'none')

	const uploaded = page.waitForResponse(
		(response) =>
			response.request().method() === 'POST'
			&& response.url().includes('/api/v3/header-images'),
	)
	await page.locator('input[type="file"]').setInputFiles({
		name,
		mimeType: 'image/png',
		buffer: await createMedia(page, 'image'),
	})
	expect((await uploaded).status()).toBe(201)
	const item = page.getByRole('listitem').filter({ hasText: name })
	await expect(item.getByRole('textbox', { name: 'Title' })).toHaveValue(title)
	expect(await pickerNames(page.request)).toContain(name)

	const described = page.waitForResponse(
		(response) =>
			response.request().method() === 'PATCH'
			&& response.url().includes('/api/v3/header-images/'),
	)
	await item.getByRole('textbox', { name: 'Title' }).fill('Our team')
	await item
		.getByRole('textbox', { name: 'Description for screen readers' })
		.fill('Five people in front of a blue wall')
	await item
		.getByRole('textbox', { name: 'Description for screen readers' })
		.blur()
	expect((await described).ok()).toBeTruthy()
	await expect
		.poll(async () =>
			(await pickerImages(page.request)).find((image) => image.name === name),
		)
		.toMatchObject({
			title: 'Our team',
			alt: 'Five people in front of a blue wall',
		})

	const rejected = page.waitForResponse(
		(response) =>
			response.request().method() === 'POST'
			&& response.url().includes('/api/v3/header-images'),
	)
	await page.locator('input[type="file"]').setInputFiles({
		name: 'logo.svg',
		mimeType: 'image/svg+xml',
		buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"/>'),
	})
	expect((await rejected).status()).toBe(400)
	await expect(
		page.getByText(
			'Upload a JPEG, PNG, GIF or WebP image whose file name ends in the extension of its type.',
		),
	).toBeVisible()

	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { headerImage: { library: name } },
	})

	await party.click({ force: true })
	await expect(party).not.toBeChecked()
	await expect(partyImage).toHaveCSS('filter', 'grayscale(1)')
	await expect
		.poll(() => pickerNames(page.request))
		.not.toContain('nextcloud-party.webp')
	const hiddenPick = await page.request.patch(
		`../ocs/v2.php/apps/forms/api/v3/forms/${form.id}`,
		{
			data: {
				keyValuePairs: { headerImage: { library: 'nextcloud-party.webp' } },
			},
			headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
		},
	)
	expect(hiddenPick.status()).toBe(400)
	await party.click({ force: true })
	await expect(party).toBeChecked()
	await expect(partyImage).toHaveCSS('filter', 'none')
	await expect
		.poll(() => pickerNames(page.request))
		.toContain('nextcloud-party.webp')

	await page.getByRole('button', { name: 'Delete Our team' }).click()
	const dialog = page.getByRole('dialog', { name: 'Delete header image' })
	await expect(dialog).toContainText(
		'1 form shows Our team as header image and will show none after it is deleted.',
	)
	await dialog.getByRole('button', { name: 'Delete' }).click()
	await expect(page.getByText(name, { exact: true })).toHaveCount(0)
	expect(await pickerNames(page.request)).not.toContain(name)
	expect(
		(
			await page.request.get(
				`apps/forms/header-images/${encodeURIComponent(name)}`,
			)
		).status(),
	).toBe(404)
})

randomUserTest('Only admins change the header image library', async ({ page }) => {
	const response = await page.request.post(
		'../ocs/v2.php/apps/forms/api/v3/header-images',
		{
			multipart: {
				image: {
					name: 'team.png',
					mimeType: 'image/png',
					buffer: await createMedia(page, 'image'),
				},
			},
			headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
		},
	)
	expect(response.status()).toBe(403)
	expect(
		(
			await page.request.delete(
				'../ocs/v2.php/apps/forms/api/v3/header-images/nextcloud-party.webp',
				{
					headers: {
						'OCS-APIRequest': 'true',
						Accept: 'application/json',
					},
				},
			)
		).status(),
	).toBe(403)
})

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

test('Admins upload, describe, replace, hide and delete header images', async ({
	page,
}) => {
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
	const uploadInput = page.locator('input[type="file"]').first()
	await uploadInput.setInputFiles({
		name,
		mimeType: 'image/png',
		buffer: await createMedia(page, 'image'),
	})
	expect((await uploaded).status()).toBe(201)
	const uploadedGroup = page.getByRole('region', { name: 'Uploaded' })
	const shippedGroup = page.getByRole('region', { name: 'Shipped with Forms' })
	const item = uploadedGroup
		.getByRole('listitem')
		.filter({ hasText: `File: ${name}` })
	await expect(item.getByRole('switch', { name: title })).toBeChecked()
	await expect(
		shippedGroup
			.getByRole('listitem')
			.last()
			.getByRole('switch', { name: 'Shapes', exact: true }),
	).toBeVisible()
	expect(
		await uploadedGroup.evaluate(
			(uploaded, shipped) =>
				uploaded.compareDocumentPosition(shipped!)
				& Node.DOCUMENT_POSITION_FOLLOWING,
			await shippedGroup.elementHandle(),
		),
	).toBeTruthy()
	expect(await pickerNames(page.request)).toContain(name)

	const described = page.waitForResponse(
		(response) =>
			response.request().method() === 'PATCH'
			&& response.url().includes('/api/v3/header-images/'),
	)
	await item.getByRole('button', { name: `Actions for ${title}` }).click()
	await page.getByRole('menuitem', { name: 'Edit header image' }).click()
	const edit = page.getByRole('dialog', { name: `Edit ${title}` })
	await edit.getByRole('textbox', { name: 'Title' }).fill('Our team')
	await edit
		.getByRole('textbox', { name: 'Description for screen readers' })
		.fill('Five people in front of a blue wall')
	await edit.getByRole('button', { name: 'Save' }).click()
	expect((await described).ok()).toBeTruthy()
	await expect(edit).toHaveCount(0)
	await expect(item.getByRole('switch', { name: 'Our team' })).toBeVisible()
	await expect(item).toContainText('Five people in front of a blue wall')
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
	await uploadInput.setInputFiles({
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

	await item.getByRole('button', { name: 'Actions for Our team' }).click()
	await page.getByRole('menuitem', { name: 'Edit header image' }).click()
	const replace = page.getByRole('dialog', { name: 'Edit Our team' })
	await expect(replace.locator(':focus')).toBeVisible()
	const replaceInput = page.locator('input[type="file"]').nth(1)
	await expect(replaceInput).toHaveAttribute('accept', '.png')
	await replaceInput.setInputFiles({
		name: 'team.jpg',
		mimeType: 'image/jpeg',
		buffer: await createMedia(page, 'image'),
	})
	await expect(
		page.getByText(
			`"team.jpg" cannot replace ${name}. Choose an image with the file extension .png.`,
		),
	).toBeVisible()
	const previewSrc = await item.locator('img').getAttribute('src')
	const replaced = page.waitForResponse(
		(response) =>
			response.request().method() === 'POST'
			&& response
				.url()
				.includes(`/api/v3/header-images/${encodeURIComponent(name)}`),
	)
	await replaceInput.setInputFiles({
		name: 'new team.png',
		mimeType: 'image/png',
		buffer: await createMedia(page, 'image'),
	})
	expect((await replaced).status()).toBe(200)
	await expect(item.locator('img')).toHaveAttribute('src', /\?v=[0-9a-z]+$/)
	await expect(item.locator('img')).not.toHaveAttribute('src', previewSrc!)
	await replace.getByRole('button', { name: 'Cancel' }).click()
	expect(
		(await pickerImages(page.request)).find((image) => image.name === name),
	).toMatchObject({ title: 'Our team' })
	const actions = item.getByRole('button', { name: 'Actions for Our team' })
	await expect(actions).toBeFocused()

	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { headerImage: { library: name } },
	})

	await party.press('Space')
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
	await party.press('Space')
	await expect(party).toBeChecked()
	await expect(partyImage).toHaveCSS('filter', 'none')
	await expect
		.poll(() => pickerNames(page.request))
		.toContain('nextcloud-party.webp')

	const offerShipped = page.getByRole('switch', {
		name: 'Offer shipped images',
	})
	await offerShipped.press('Space')
	await expect(offerShipped).not.toBeChecked()
	await expect(shippedGroup.getByRole('listitem')).toHaveCount(0)
	await expect
		.poll(async () =>
			(await pickerNames(page.request)).filter((image) =>
				image.startsWith('nextcloud-'),
			),
		)
		.toEqual([])
	expect(await pickerNames(page.request)).toContain(name)
	await offerShipped.press('Space')
	await expect(offerShipped).toBeChecked()
	await expect(party).toBeVisible()
	await expect
		.poll(() => pickerNames(page.request))
		.toContain('nextcloud-party.webp')

	const uploadedSwitch = item.getByRole('switch', { name: 'Our team' })
	await expect(uploadedSwitch).toBeChecked()
	await uploadedSwitch.press('Space')
	await expect(uploadedSwitch).not.toBeChecked()
	await expect.poll(() => pickerNames(page.request)).not.toContain(name)
	await uploadedSwitch.press('Space')
	await expect(uploadedSwitch).toBeChecked()
	await expect.poll(() => pickerNames(page.request)).toContain(name)

	await actions.click()
	await page.getByRole('menuitem', { name: 'Delete header image' }).click()
	const dialog = page.getByRole('dialog', { name: 'Delete header image' })
	const cancel = dialog.getByRole('button', { name: 'Cancel' })
	await expect(cancel).toBeFocused()
	await cancel.press('Enter')
	await expect(actions).toBeFocused()
	await actions.press('Enter')
	await page.getByRole('menuitem', { name: 'Delete header image' }).click()
	await expect(dialog).toContainText(
		'1 form shows Our team as header image and will show none after it is deleted.',
	)
	await dialog.getByRole('button', { name: 'Delete' }).click()
	await expect(item).toHaveCount(0)
	await expect(
		uploadedGroup.getByRole('button').and(page.locator(':focus')),
	).toBeVisible()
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

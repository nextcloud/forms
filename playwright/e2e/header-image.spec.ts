/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page, Request } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'
import {
	createMedia,
	setSharePermissions,
	sharePublicly,
} from '../support/media.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest)

const ADD = 'Add header image'
const LINK = 'Link of the header image'
const ALT = 'Description for screen readers'
const INVALID =
	'Use the public share link of an image from this instance, without a password and with downloads allowed.'
const EDITABLE = 'can use this share link to change or delete the file'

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

test.describe('Header image', () => {
	test('Is added, described and removed in the editor', async ({
		page,
		appNavigation,
		form,
	}) => {
		const link = await sharePublicly(
			page,
			'header.png',
			await createMedia(page, 'image'),
		)
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Header image test form')

		await page.getByRole('button', { name: ADD }).click()
		const address = page.getByRole('textbox', { name: LINK })
		await expect(address).toBeFocused()

		await address.fill('https://example.com/photo.png')
		await expect(page.getByText(INVALID)).toBeVisible()
		await expect(address).toHaveAttribute('aria-invalid', 'true')
		await expect(page.getByRole('textbox', { name: ALT })).toHaveCount(0)

		let saves = 0
		const countSave = (request: Request) => {
			if (
				request.method() === 'PATCH'
				&& (request.postData() ?? '').includes('headerImage')
			) {
				saves++
			}
		}
		page.on('request', countSave)
		await address.fill(link.slice(0, -2))
		await page.waitForTimeout(2000)
		page.off('request', countSave)
		expect(saves).toBe(0)
		const typedSave = await waitForHeaderImageSave(page)
		expect(
			typedSave.request().postDataJSON().keyValuePairs.headerImage.url,
		).toBe(link.slice(0, -2))

		const saved = waitForHeaderImageSave(page)
		await address.fill(link)
		await address.press('Enter')
		expect((await saved).ok()).toBeTruthy()
		await expect(page.getByText(INVALID)).toHaveCount(0)
		await expect(address).not.toHaveAttribute('aria-invalid')
		const image = page.getByRole('main').locator('header img')
		await expect(image).toHaveAttribute('alt', '')
		await expect(image).toHaveAttribute(
			'src',
			/\/apps\/files_sharing\/publicpreview\/[A-Za-z0-9-]+\?x=1600&y=1600&a=1$/,
		)

		const cleared = waitForHeaderImageSave(page)
		await address.fill('')
		await cleared
		await expect(image).toHaveCount(0)
		await expect(address).toBeFocused()
		const restored = waitForHeaderImageSave(page)
		await address.fill(link)
		await address.press('Enter')
		await restored

		const described = waitForHeaderImageSave(page)
		await page.getByRole('textbox', { name: ALT }).fill('Our team')
		await described
		await page.reload()
		await expect(page.getByRole('img', { name: 'Our team' })).toBeVisible()
		await expect(page.getByRole('textbox', { name: LINK })).toHaveValue(link)

		const removed = waitForHeaderImageSave(page)
		await page.getByRole('button', { name: 'Remove header image' }).click()
		await removed
		await expect(page.getByRole('main').locator('header img')).toHaveCount(0)
		await expect(page.getByRole('button', { name: ADD })).toBeFocused()
		await page.reload()
		await expect(page.getByRole('button', { name: ADD })).toBeVisible()
		await expect(page.getByRole('main').locator('header img')).toHaveCount(0)
	})

	test('Warns about a share link that allows editing the header image', async ({
		page,
		appNavigation,
		form,
	}) => {
		const image = await createMedia(page, 'image')
		const editableLink = await sharePublicly(page, 'editable.png', image, 3)
		const readOnlyLink = await sharePublicly(page, 'read-only.png', image)
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Header image warning form')
		await page.getByRole('button', { name: ADD }).click()
		const address = page.getByRole('textbox', { name: LINK })
		const warning = page.getByRole('alert').filter({ hasText: EDITABLE })

		const editableSave = waitForHeaderImageSave(page)
		await address.fill(editableLink)
		await address.press('Enter')
		await editableSave
		await expect(warning).toBeVisible()
		const described = waitForHeaderImageSave(page)
		await page.getByRole('textbox', { name: ALT }).fill('Our team')
		await described
		await expect(warning).toBeVisible()

		const readOnlySave = waitForHeaderImageSave(page)
		await address.fill(readOnlyLink)
		await address.press('Enter')
		await readOnlySave
		await expect(page.getByRole('img', { name: 'Our team' })).toBeVisible()
		await expect(warning).toHaveCount(0)

		await setSharePermissions(page, 'read-only.png', 3)
		await page.reload()
		await expect(warning).toBeVisible()
		await setSharePermissions(page, 'read-only.png', 1)
		await page.reload()
		await expect(page.getByRole('img', { name: 'Our team' })).toBeVisible()
		await expect(warning).toHaveCount(0)
	})

	test('Rejects the share link of a file that is no image', async ({
		page,
		appNavigation,
		form,
	}) => {
		const link = await sharePublicly(
			page,
			'notes.txt',
			Buffer.from('Not an image'),
		)
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Header image test form')

		await page.getByRole('button', { name: ADD }).click()
		const rejected = waitForHeaderImageSave(page)
		await page.getByRole('textbox', { name: LINK }).fill(link)
		await page.getByRole('textbox', { name: LINK }).press('Enter')
		expect((await rejected).status()).toBe(400)
		await expect(page.getByText(INVALID)).toBeVisible()

		const retried = waitForHeaderImageSave(page)
		await page.getByRole('textbox', { name: LINK }).press('Enter')
		expect((await retried).status()).toBe(400)
		await expect(page.getByText(INVALID)).toBeVisible()
		await expect(page.getByRole('main').locator('header img')).toHaveCount(0)
	})
})

for (const view of ['s', 'embed'] as const) {
	test(`${view === 's' ? 'A public' : 'An embedded'} form shows the header image above its title`, async ({
		page,
		browser,
		baseURL,
	}) => {
		const link = await sharePublicly(
			page,
			'header.png',
			await createMedia(page, 'image'),
			3,
		)
		const form = await api(page.request, 'POST', '/forms')
		await api(page.request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: {
				title: 'Header image form',
				headerImage: { url: link, alt: 'Our team' },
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
		const image = visitor.getByRole('img', { name: 'Our team' })
		await expect(image).toBeVisible()
		await expect
			.poll(() => image.evaluate((img: HTMLImageElement) => img.naturalWidth))
			.toBeGreaterThan(0)
		const title = visitor.getByRole('heading', { name: 'Header image form' })
		const [imageBox, titleBox] = [
			await image.boundingBox(),
			await title.boundingBox(),
		]
		expect(imageBox!.y + imageBox!.height).toBeLessThanOrEqual(titleBox!.y)
		expect(imageBox!.width / imageBox!.height).toBeCloseTo(4, 1)
		await expect(visitor.getByRole('alert')).toHaveCount(0)
		const publicForm = await visitor
			.locator('#initial-state-forms-form')
			.getAttribute('value')
			.then((value) => JSON.parse(atob(value!)))
		expect(publicForm.headerImage).toEqual({ url: link, alt: 'Our team' })

		await visitor.setViewportSize({ width: 320, height: 640 })
		await expect(image).toBeVisible()
		expect(
			await visitor.evaluate(
				() =>
					document.documentElement.scrollWidth
					<= document.documentElement.clientWidth,
			),
		).toBe(true)
		await visitor.close()
	})
}

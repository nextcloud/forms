/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'
import {
	getInsertedLink,
	loadScript,
	resolveReference,
	showPicker,
} from '../support/reference.ts'

const test = mergeTests(randomUserTest)

/**
 * @param page the page of the owner
 * @param title the title of the form
 * @param properties properties to set one after the other
 */
async function createForm(
	page: Page,
	title: string,
	properties: Record<string, unknown> = {},
) {
	const form = await api(page.request, 'POST', '/forms')
	for (const [key, value] of Object.entries({ title, ...properties })) {
		await api(page.request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: { [key]: value },
		})
	}
	return form
}

test.describe('Smart Picker', () => {
	test('Lists favorites first and tells which forms take no responses', async ({
		page,
	}) => {
		const now = Math.floor(Date.now() / 1000)
		const favorite = await createForm(page, 'Favorite')
		await api(page.request, 'POST', `/forms/${favorite.id}/favorite`)
		await createForm(page, 'Old', { state: 2 })
		await createForm(page, 'Döne', { state: 1 })
		await createForm(page, 'Over', { expires: now - 60 })
		await createForm(page, 'Soon', { opens: now + 3600 })

		const picker = await showPicker(page)
		const forms = picker.getByRole('listitem')
		await expect(forms).toHaveCount(5)
		await expect(forms.first()).toHaveText('Favorite')
		await expect(picker.locator('input')).toBeFocused()
		await expect(picker.getByRole('status')).toHaveText('5 forms found')
		for (const title of [
			'Old (archived)',
			'Döne (closed)',
			'Over (closed)',
			'Soon (not open yet)',
		]) {
			await expect(picker.getByRole('button', { name: title })).toBeVisible()
		}

		await picker
			.getByRole('textbox')
			.or(picker.getByRole('searchbox'))
			.fill('do')
		await expect(forms).toHaveText(['Döne (closed)'])
		await expect(picker.getByRole('status')).toHaveText('1 form found')
		await picker
			.getByRole('textbox')
			.or(picker.getByRole('searchbox'))
			.fill('xyz')
		await expect(picker.getByText('No forms found')).toBeVisible()
	})

	test('The owner chooses between the internal, public and results link', async ({
		page,
	}) => {
		const form = await createForm(page, 'Team offsite')
		const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
			permissions: ['submit', 'results_summary'],
		})
		await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
			permissions: ['submit', 'embed'],
		})

		const picker = await showPicker(page)
		await picker.getByRole('button', { name: 'Team offsite' }).click()
		const links = picker.getByRole('radio')
		await expect(links).toHaveCount(3)
		await expect(links.first()).toBeChecked()
		await expect(links.first()).toBeFocused()

		await picker.getByRole('button', { name: 'Back' }).click()
		const chosen = picker.getByRole('button', { name: 'Team offsite' })
		await expect(chosen).toBeFocused()
		await chosen.click()

		await links.nth(1).check({ force: true })
		await picker.getByRole('button', { name: 'Insert' }).click()
		const link = await getInsertedLink(page)
		expect(link).toMatch(new RegExp(`/apps/forms/s/${share.shareWith}$`))
		expect((await resolveReference(page, link))?.richObject.title).toBe(
			'Team offsite',
		)

		await links.nth(2).check({ force: true })
		await picker.getByRole('button', { name: 'Insert' }).click()
		expect(await getInsertedLink(page)).toMatch(
			new RegExp(`/apps/forms/${form.hash}/results$`),
		)
	})

	test('A respondent sees who can open the internal link before inserting it', async ({
		page,
		browser,
		baseURL,
	}) => {
		const form = await createForm(page, 'Lunch')
		const user = await createRandomUser()
		await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 0,
			shareWith: user.userId,
			permissions: ['submit'],
		})
		const other = await browser.newPage({ storageState: undefined, baseURL })
		await login(other.request, user)
		const picker = await showPicker(other)
		await picker.getByRole('button', { name: 'Lunch' }).click()
		await expect(picker.getByRole('radio')).toHaveCount(1)
		await expect(picker.getByRole('radio')).toBeChecked()
		await expect(
			picker.getByText('Only works for logged in accounts with access rights'),
		).toBeVisible()
		await picker.getByRole('button', { name: 'Insert' }).click()
		expect(await getInsertedLink(other)).toMatch(
			new RegExp(`/apps/forms/${form.hash}$`),
		)
		await other.close()
	})

	test('Other links are only offered to people who can edit the form', async ({
		page,
		browser,
		baseURL,
	}) => {
		const form = await createForm(page, 'Survey')
		const user = await createRandomUser()
		await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
			permissions: ['submit'],
		})
		const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 0,
			shareWith: user.userId,
			permissions: ['submit', 'results'],
		})
		const other = await browser.newPage({ storageState: undefined, baseURL })
		await login(other.request, user)
		const openForm = async () => {
			const picker = await showPicker(other)
			await picker.getByRole('button', { name: 'Survey' }).click()
			await expect(picker.getByRole('radio').first()).toBeFocused()
			return picker
		}

		const picker = await openForm()
		await expect(picker.getByRole('radio')).toHaveCount(1)
		await expect(picker.getByText('Internal link')).toBeVisible()

		await api(page.request, 'PATCH', `/forms/${form.id}/shares/${share.id}`, {
			keyValuePairs: { permissions: ['submit', 'results', 'edit'] },
		})
		await expect((await openForm()).getByRole('radio')).toHaveCount(3)
		await other.close()
	})

	test('The owner is told if nobody else can open the link', async ({ page }) => {
		const hint = 'Only you can open it'
		const form = await createForm(page, 'Draft')
		await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
			permissions: ['submit'],
		})
		const openForm = async () => {
			const picker = await showPicker(page)
			await picker.getByRole('button', { name: 'Draft' }).click()
			await expect(picker.getByRole('radio')).toHaveCount(3)
			return picker
		}
		await expect((await openForm()).getByText(hint)).toHaveCount(2)

		await api(page.request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: {
				access: { permitAllUsers: true, showToAllUsers: false },
			},
		})
		await expect((await openForm()).getByText(hint)).toHaveCount(0)
	})

	test('Public links are left out if they are not allowed', async ({ page }) => {
		const form = await createForm(page, 'Internal')
		await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
			permissions: ['submit'],
		})
		const picker = await showPicker(page, false)
		await picker.getByRole('button', { name: 'Internal' }).click()
		await expect(picker.getByRole('radio')).toHaveCount(2)
		await expect(picker.getByText('Share link')).toHaveCount(0)
	})

	test('Every public link tells which results it shows', async ({ page }) => {
		const form = await createForm(page, 'Results')
		for (const permissions of [
			['submit'],
			['submit', 'results_summary'],
			['submit', 'results_summary', 'results_responses'],
		]) {
			await api(page.request, 'POST', `/forms/${form.id}/shares`, {
				shareType: 3,
				permissions,
			})
		}

		const picker = await showPicker(page)
		await picker.getByRole('button', { name: 'Results' }).click()
		for (const number of [1, 2, 3]) {
			await expect(picker.getByText(`Share link (${number})`)).toBeVisible()
		}
		await expect(
			picker.getByText('shows the summary of the results'),
		).toHaveCount(1)
		await expect(picker.getByText('shows all responses')).toHaveCount(1)
	})

	test('A long title is shown with its status', async ({ page }) => {
		await createForm(page, 'Registration for the summer party '.repeat(6), {
			state: 1,
		})
		const picker = await showPicker(page)
		const title = picker.getByRole('listitem').locator('.button-vue__text')
		await expect(title).toHaveText(/\(closed\)$/)
		expect(
			await title.evaluate(
				(element) => element.scrollWidth - element.clientWidth,
			),
		).toBeLessThanOrEqual(0)
	})

	test('A form that is loading is marked', async ({ page }) => {
		const form = await createForm(page, 'Slow')
		let finish = () => {}
		const loading = new Promise<void>((resolve) => {
			finish = resolve
		})
		await page.route(`**/api/v3/forms/${form.id}`, async (route) => {
			await loading
			await route.continue()
		})
		const picker = await showPicker(page)
		const button = picker.getByRole('button', { name: 'Slow' })
		await button.press('Enter')
		await expect(button).toHaveAttribute('aria-busy', 'true')
		await expect(button).toBeFocused()
		await expect(picker.getByRole('status')).toHaveText('Loading …')
		finish()
		await expect(picker.getByRole('radio').first()).toBeFocused()
	})

	test('The focus stays on a form that could not be loaded', async ({ page }) => {
		const form = await createForm(page, 'Gone')
		await page.route(`**/api/v3/forms/${form.id}`, (route) => route.abort())
		const picker = await showPicker(page)
		const button = picker.getByRole('button', { name: 'Gone' })
		await button.press('Enter')
		await expect(picker.getByText('Could not load the form')).toBeVisible()
		await expect(button).toBeFocused()

		await picker.locator('input').fill('xyz')
		await expect(picker.getByText('No forms found')).toBeVisible()
	})

	test('A picker closed while it loads is not shown', async ({ page }) => {
		await page.goto('apps/forms')
		await loadScript(page)
		const html = await page.evaluate(async () => {
			const { callback, onDestroy } =
				window._vue_richtext_custom_picker_elements.forms
			const el = document.getElementById('reference')!
			const result = callback(el, { providerId: 'forms', accessible: false })
			onDestroy(el, null)
			await result
			return el.innerHTML
		})
		expect(html).toBe('')
	})

	test('Guests without an account get previews but no picker', async ({
		page,
		browser,
		baseURL,
	}) => {
		const form = await createForm(page, 'Public')
		const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
			permissions: ['submit'],
		})
		const guest = await browser.newPage({ storageState: undefined, baseURL })
		const getRegistered = async (target: Page) => {
			await loadScript(target)
			return target.evaluate(() => ({
				preview: 'forms_form' in window._vue_richtext_widgets,
				picker: 'forms' in window._vue_richtext_custom_picker_elements,
			}))
		}

		await page.goto('apps/forms')
		expect(await getRegistered(page)).toEqual({ preview: true, picker: true })
		await guest.goto(`apps/forms/s/${share.shareWith}`)
		expect(await getRegistered(guest)).toEqual({ preview: true, picker: false })
		await guest.close()
	})
})

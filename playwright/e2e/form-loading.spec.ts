/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect } from '@playwright/test'
import { test } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'
import { SubmitSection } from '../support/sections/SubmitSection.ts'

async function hideFormFromLists(page: Page, hash: string) {
	await page.route(
		/\/ocs\/v2\.php\/apps\/forms\/api\/v3\/forms(?:\?.*)?$/,
		async (route) => {
			const response = await route.fetch()
			const body = await response.json()
			body.ocs.data = body.ocs.data.filter(
				(form: { hash: string }) => form.hash !== hash,
			)
			await route.fulfill({ response, json: body })
		},
	)
}

test('An inaccessible form redirects after the server denies access', async ({
	page,
	browser,
	baseURL,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const otherUser = await createRandomUser()
	const otherPage = await browser.newPage({ baseURL, storageState: undefined })
	await login(otherPage.request, otherUser)
	await otherPage.goto('apps/forms/')
	await otherPage.clock.install()
	let requests = 0
	otherPage.on('request', (request) => {
		if (request.url().endsWith(`/api/v3/forms/${form.id}`)) {
			requests++
		}
	})
	const response = otherPage.waitForResponse((response) =>
		response.url().endsWith(`/api/v3/forms/${form.id}`),
	)

	await otherPage.goto(`apps/forms/${form.hash}/submit`)
	expect((await response).status()).toBe(403)
	await otherPage.waitForURL(/apps\/forms\/?$/)
	await expect(otherPage.getByText('Form not found', { exact: true })).toHaveCount(
		1,
	)
	await otherPage.clock.runFor(750)
	expect(requests).toBe(1)
	await otherPage.goBack()
	await otherPage.waitForURL(/apps\/forms\/?$/)
	expect(requests).toBe(1)
	await otherPage.close()
})

for (const status of [403, 404] as const) {
	test(`A ${status} form loading error redirects without retrying`, async ({
		page,
	}) => {
		const form = await api(page.request, 'POST', '/forms')
		await hideFormFromLists(page, form.hash)
		await page.clock.install()
		let requests = 0
		await page.route(
			`**/ocs/v2.php/apps/forms/api/v3/forms/${form.id}`,
			async (route) => {
				requests++
				await route.fulfill({ status })
			},
		)

		await page.goto(`apps/forms/${form.hash}/submit`)
		await page.waitForURL(/apps\/forms\/?$/)
		await expect(page.getByText('Form not found', { exact: true })).toHaveCount(
			1,
		)
		await page.clock.runFor(750)
		expect(requests).toBe(1)
	})
}

for (const { status, message } of [
	{ status: 429, message: 'Too many requests' },
	{ status: 500, message: 'An error occurred while loading the form' },
	{ status: 'network', message: 'An error occurred while loading the form' },
] as const) {
	test(`A ${status} form loading error keeps the link for a manual reload`, async ({
		page,
	}) => {
		const form = await api(page.request, 'POST', '/forms')
		await api(page.request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: { title: 'Reloaded form' },
		})
		await hideFormFromLists(page, form.hash)
		await page.clock.install()
		let requests = 0
		let fail = true
		await page.route(
			`**/ocs/v2.php/apps/forms/api/v3/forms/${form.id}`,
			async (route) => {
				requests++
				if (!fail) {
					await route.continue()
				} else if (status === 'network') {
					await route.abort('failed')
				} else {
					await route.fulfill({ status })
				}
			},
		)

		await page.goto(`apps/forms/${form.hash}/submit`)
		await expect(page.getByRole('alert', { name: message })).toBeVisible()
		await expect(
			page.getByText('Please reload the page or try again later.'),
		).toBeVisible()
		await expect(page).toHaveURL(new RegExp(`/apps/forms/${form.hash}/submit$`))
		await page.clock.runFor(750)
		expect(requests).toBe(1)

		fail = false
		await page.reload()
		await expect(
			page.getByRole('heading', { name: 'Reloaded form' }),
		).toBeVisible()
		expect(requests).toBe(2)
	})
}

for (const view of ['edit', 'submit', 'results'] as const) {
	test(`A listed form that fails to load in the ${view} view can be loaded again`, async ({
		page,
	}) => {
		const form = await api(page.request, 'POST', '/forms')
		await api(page.request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: { title: 'Retried form' },
		})
		const url = `**/ocs/v2.php/apps/forms/api/v3/forms/${form.id}`
		await page.route(url, (route) => route.fulfill({ status: 500 }))

		await page.goto(`apps/forms/${form.hash}/${view}`)
		const retry = page.getByRole('button', { name: 'Try again' })
		await retry.click()
		await expect(retry).toBeVisible()
		await expect(page.getByRole('textbox', { name: 'Form title' })).toHaveCount(
			0,
		)

		await page.unroute(url)
		await retry.click()
		await expect(
			view === 'edit'
				? page.getByRole('textbox', { name: 'Form title' })
				: page.getByRole('heading', { name: 'Retried form' }),
		).toBeFocused()
		await expect(retry).toHaveCount(0)
	})
}

test('The start page tells when the lists of forms cannot be loaded', async ({
	page,
}) => {
	await api(page.request, 'POST', '/forms')
	await page.route(/\/api\/v3\/forms\?type=(owned|shared)$/, (route) =>
		route.fulfill({ status: 500 }),
	)
	await page.goto('apps/forms')

	await expect(
		page.getByRole('alert').filter({ hasText: 'Please reload the page' }),
	).toContainText('An error occurred while loading the forms list')
	await expect(page.getByText('No forms created yet')).toHaveCount(0)
})

test('A form missing from the lists loads once and refreshes after submission', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: { title: 'Partial form' },
	})
	await api(page.request, 'POST', `/forms/${form.id}/questions`, {
		type: 'short',
		text: 'Your name',
	})
	await hideFormFromLists(page, form.hash)
	let requests = 0
	page.on('request', (request) => {
		if (request.url().endsWith(`/api/v3/forms/${form.id}`)) {
			requests++
		}
	})

	await page.goto(`apps/forms/${form.hash}/submit`)
	await expect(page.getByRole('heading', { name: 'Partial form' })).toBeVisible()
	expect(requests).toBe(1)
	const submitView = new SubmitSection(page)
	await submitView.fillText('Your name', 'Alice')
	expect((await submitView.submit()).ok()).toBe(true)
	await expect(submitView.successMessage).toBeVisible()
	await expect.poll(() => requests).toBe(2)
})

test('Navigating away clears a temporary error and loads a listed form', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	const otherForm = await api(page.request, 'POST', '/forms')
	await api(page.request, 'PATCH', `/forms/${otherForm.id}`, {
		keyValuePairs: { title: 'Available form' },
	})
	await hideFormFromLists(page, form.hash)
	await page.route(`**/ocs/v2.php/apps/forms/api/v3/forms/${form.id}`, (route) =>
		route.fulfill({ status: 429 }),
	)
	let otherRequests = 0
	page.on('request', (request) => {
		if (request.url().endsWith(`/api/v3/forms/${otherForm.id}`)) {
			otherRequests++
		}
	})

	await page.goto(`apps/forms/${form.hash}/submit`)
	await expect(page.getByText('Too many requests', { exact: true })).toBeVisible()
	await expect(page).not.toHaveTitle(/Overview/)
	await page.getByRole('link', { name: /Available form/ }).click()
	await expect(page.getByRole('heading', { name: 'Available form' })).toBeVisible()
	await expect(page.getByText('Too many requests', { exact: true })).toHaveCount(0)
	expect(otherRequests).toBe(1)
})

test('An unknown initial hash does not request an invalid form ID', async ({
	page,
}) => {
	let requests = 0
	page.on('request', (request) => {
		if (request.url().endsWith('/api/v3/forms/invalid')) {
			requests++
		}
	})
	await page.clock.install()
	await page.goto('apps/forms/UnknownFormHash123456789/submit')
	await page.waitForURL(/apps\/forms\/?$/)
	await expect(page.getByText('Form not found', { exact: true })).toBeVisible()
	await page.clock.runFor(750)
	expect(requests).toBe(0)
})

for (const mismatch of ['hash', 'permission'] as const) {
	test(`A response with a mismatched ${mismatch} is treated as not found`, async ({
		page,
	}) => {
		const form = await api(page.request, 'POST', '/forms')
		await hideFormFromLists(page, form.hash)
		await page.route(
			`**/ocs/v2.php/apps/forms/api/v3/forms/${form.id}`,
			async (route) => {
				const response = await route.fetch()
				const body = await response.json()
				if (mismatch === 'hash') {
					body.ocs.data.hash = 'AnotherFormHash123456789'
				} else {
					body.ocs.data.permissions = []
				}
				await route.fulfill({ response, json: body })
			},
		)
		await page.goto(`apps/forms/${form.hash}/submit`)
		await page.waitForURL(/apps\/forms\/?$/)
		await expect(page.getByText('Form not found', { exact: true })).toBeVisible()
	})
}

test('A different unlisted history route does not use the initial form ID', async ({
	page,
}) => {
	const form = await api(page.request, 'POST', '/forms')
	await hideFormFromLists(page, form.hash)
	let requests = 0
	page.on('request', (request) => {
		if (request.url().endsWith(`/api/v3/forms/${form.id}`)) {
			requests++
		}
	})
	await page.goto(`apps/forms/${form.hash}/submit`)
	await expect(page.getByRole('heading', { name: 'New form' })).toBeVisible()
	await page.evaluate(() => {
		history.pushState(
			{},
			'',
			location.pathname.replace(
				/\/[^/]+\/submit$/,
				'/AnotherFormHash123456789/submit',
			),
		)
		window.dispatchEvent(new PopStateEvent('popstate'))
	})
	await page.waitForURL(/apps\/forms\/?$/)
	await expect(page.getByText('Form not found', { exact: true })).toBeVisible()
	expect(requests).toBe(1)
})

for (const outcome of ['failure', 'success'] as const) {
	test(`A delayed ${outcome} is ignored after navigating to another form`, async ({
		page,
	}) => {
		const form = await api(page.request, 'POST', '/forms')
		await api(page.request, 'PATCH', `/forms/${form.id}`, {
			keyValuePairs: { title: 'Pending form' },
		})
		const otherForm = await api(page.request, 'POST', '/forms')
		await api(page.request, 'PATCH', `/forms/${otherForm.id}`, {
			keyValuePairs: { title: 'Other form' },
		})
		await hideFormFromLists(page, form.hash)

		let releaseRequest: () => void = () => {}
		const delayedResponse = new Promise<void>((resolve) => {
			releaseRequest = resolve
		})
		let requestStarted: () => void = () => {}
		const request = new Promise<void>((resolve) => {
			requestStarted = resolve
		})
		const formUrl = `**/ocs/v2.php/apps/forms/api/v3/forms/${form.id}`
		await page.route(formUrl, async (route) => {
			requestStarted()
			await delayedResponse
			if (outcome === 'failure') {
				await route.fulfill({ status: 403 })
			} else {
				await route.continue()
			}
		})

		await page.goto(`apps/forms/${form.hash}/submit`)
		await request
		await page.getByRole('link', { name: /Other form/ }).click()
		await page.waitForURL(new RegExp(`/apps/forms/${otherForm.hash}/`))
		const response = page.waitForResponse(formUrl)
		releaseRequest()
		await (await response).finished()
		await expect(page.getByRole('heading', { name: 'Other form' })).toBeVisible()
		await expect(page).toHaveURL(new RegExp(`/apps/forms/${otherForm.hash}/`))
		await expect(page.getByText('Form not found', { exact: true })).toHaveCount(
			0,
		)
		await expect(page.getByRole('link', { name: /Pending form/ })).toHaveCount(0)
	})
}

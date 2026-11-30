/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Page } from '@playwright/test'
import type { IncomingHttpHeaders, Server } from 'node:http'

import { getContainer, runOcc } from '@nextcloud/e2e-test-server/docker'
import { expect, mergeTests, request } from '@playwright/test'
import { createHmac } from 'node:crypto'
import { createServer } from 'node:http'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { api } from '../support/helpers.ts'

const test = mergeTests(randomUserTest, submitTest)

const SECRET = 'e2e-result-webhook-secret'
const SUBMISSION_MESSAGE = 'Thanks, your receipt was filed.'

/**
 * How the test receiver answers per path, like a flow behind the result webhook would
 */
const ANSWERS: Record<string, { status: number; body?: string; delayMs?: number }> =
	{
		'/ok': {
			status: 200,
			body: JSON.stringify({ markdown: 'Saved. **$1,800** left for Q4.' }),
			delayMs: 1500,
		},
		'/html': {
			status: 200,
			body: JSON.stringify({
				markdown:
					'**Mock** <script>alert(1)</script> <img src=x onerror=alert(2)>',
			}),
		},
		'/link': {
			status: 200,
			body: JSON.stringify({
				markdown: 'See the [budget sheet](https://sheets.example.com/q4).',
			}),
		},
		'/empty': { status: 200 },
		'/accepted': { status: 202 },
		'/accepted-md': {
			status: 202,
			body: JSON.stringify({ markdown: 'Your receipt is being **checked**.' }),
		},
		'/error': { status: 500, body: '{"error":"boom"}' },
		// Longer than the timeout set below
		'/slow': {
			status: 200,
			body: JSON.stringify({ markdown: 'too late' }),
			delayMs: 6000,
		},
	}

interface ReceivedRequest {
	path: string
	headers: IncomingHttpHeaders
	body: string
}

let receiver: Server
let receiverUrl: string
const received: ReceivedRequest[] = []

/**
 * Change a Forms admin setting through the web, as the admin settings page does.
 * Changes made with occ reach the web server only after its app config cache expires.
 *
 * @param configKey the setting
 * @param configValue its new value
 */
async function setFormsConfig(configKey: string, configValue: unknown) {
	const admin = await request.newContext({
		baseURL: test.info().project.use.baseURL,
		// Nextcloud does not challenge with a 401, so send the credentials right away
		httpCredentials: { username: 'admin', password: 'admin', send: 'always' },
		extraHTTPHeaders: { 'OCS-APIRequest': 'true' },
	})
	const response = await admin.patch('apps/forms/config', {
		data: { configKey, configValue },
	})
	expect(response.ok(), await response.text()).toBeTruthy()
	await admin.dispose()
}

/**
 * Create a form with one short question and the given result webhook, as the logged in user
 *
 * @param request the request context of the logged in page
 * @param path the receiver path the webhook calls
 * @param submissionMessage the custom submission message, null for the default one
 */
async function createFormWithWebhook(
	request: APIRequestContext,
	path: string,
	submissionMessage: string | null = SUBMISSION_MESSAGE,
) {
	const form = await api(request, 'POST', '/forms')
	await api(request, 'POST', `/forms/${form.id}/questions`, {
		type: 'short',
		text: 'Amount',
	})
	await api(request, 'PATCH', `/forms/${form.id}`, {
		keyValuePairs: {
			title: 'Receipts',
			submissionMessage,
			resultWebhookUrl: receiverUrl + path,
			resultWebhookSecret: SECRET,
		},
	})
	return form as { id: number; hash: string }
}

/**
 * Open the result webhook settings of a form in the sidebar
 *
 * @param page the current page
 * @param hash the hash of the form
 */
async function openWebhookSettings(page: Page, hash: string) {
	await page.goto(`apps/forms/${hash}/edit`)
	await page.getByRole('button', { name: /Share/ }).click()
	await page.getByRole('tab', { name: /Settings/ }).click()
	await expect(page.getByRole('switch', { name: 'Result webhook' })).toBeAttached()
}

/**
 * Change the webhook URL in the sidebar
 *
 * @param page the current page
 * @param url the new URL
 */
async function changeWebhookUrl(page: Page, url: string) {
	const field = page.getByRole('textbox', { name: 'Webhook URL' })
	await field.fill(url)
	await field.press('Enter')
}

/**
 * OCS answer of the result endpoint, for faking it in the browser
 *
 * @param status the HTTP status
 * @param data the OCS data
 */
function ocsAnswer(status: number, data: unknown) {
	return {
		status,
		contentType: 'application/json',
		body: JSON.stringify({
			ocs: { meta: { status: 'ok', statuscode: status }, data },
		}),
	}
}

const RESULT_URL = '**/submissions/*/result'
const FAILED_TEXT =
	'Your response was saved, but its processing could not be confirmed.'

/**
 * Answer the question and submit
 *
 * @param page the page showing the form
 */
async function submitAmount(page: Page) {
	await page.getByRole('textbox').first().fill('120.50')
	await page.getByRole('button', { name: 'Submit' }).click()
}

test.describe('Result webhook', () => {
	// The tests share the admin settings and the receiver
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async () => {
		receiver = createServer((request, response) => {
			let body = ''
			request.on('data', (chunk) => {
				body += chunk
			})
			request.on('end', () => {
				const path = request.url ?? ''
				received.push({ path, headers: request.headers, body })
				const answer = ANSWERS[path] ?? { status: 404 }
				setTimeout(() => {
					response.writeHead(
						answer.status,
						answer.body ? { 'Content-Type': 'application/json' } : {},
					)
					response.end(answer.body ?? '')
				}, answer.delayMs ?? 0)
			})
		})
		await new Promise<void>((resolve) => receiver.listen(0, '0.0.0.0', resolve))
		const port = (receiver.address() as { port: number }).port

		// The Nextcloud container reaches this test process through its network's gateway
		const inspect = await getContainer().inspect()
		const gateway = Object.values(inspect.NetworkSettings.Networks)[0].Gateway
		receiverUrl = `http://${gateway}:${port}`

		await runOcc([
			'config:system:set',
			'allow_local_remote_servers',
			'--value=true',
			'--type=boolean',
		])
		await setFormsConfig('allowResultWebhook', true)
		// Plain http is only allowed for hosts listed as http://host. localhost is a second
		// allowed host to move the webhook to, it is not called.
		await setFormsConfig('resultWebhookAllowedHosts', [
			`http://${gateway}`,
			'http://localhost',
		])
		await setFormsConfig('resultWebhookTimeout', 2)
	})

	test.afterAll(async () => {
		await setFormsConfig('allowResultWebhook', false)
		await setFormsConfig('resultWebhookAllowedHosts', [])
		await setFormsConfig('resultWebhookTimeout', 5)
		await runOcc(['config:system:delete', 'allow_local_remote_servers'])
		await new Promise((resolve) => receiver.close(resolve))
	})

	test.beforeEach(() => {
		received.length = 0
	})

	test('Editors set up the webhook and send a test request', async ({ page }) => {
		const form = await api(page.request, 'POST', '/forms')
		await api(page.request, 'POST', `/forms/${form.id}/questions`, {
			type: 'short',
			text: 'Amount',
		})
		await page.goto(`apps/forms/${form.hash}/edit`)
		await page.getByRole('button', { name: /Share/ }).click()
		await page.getByRole('tab', { name: /Settings/ }).click()

		await page
			.getByRole('switch', { name: 'Result webhook' })
			.click({ force: true })
		const url = page.getByRole('textbox', { name: 'Webhook URL' })
		await url.fill(receiverUrl + '/ok')
		await url.press('Enter')
		const secret = page.getByLabel('Secret (optional)')
		await secret.fill(SECRET)
		await secret.press('Enter')
		await expect(page.getByText('A secret is set.')).toBeVisible()

		await page.getByRole('button', { name: 'Send test request' }).click()
		await expect(
			page.getByText('The webhook processed the request.'),
		).toBeVisible()
		await expect(page.locator('.result-webhook__test-result')).toContainText(
			'Saved. $1,800 left for Q4.',
		)

		const testRequest = JSON.parse(received[0].body)
		expect(testRequest.test).toBe(true)
		expect(testRequest.submission.id).toBe(0)
	})

	test('Respondents see the submission right away, then the result', async ({
		page,
	}) => {
		const form = await createFormWithWebhook(page.request, '/ok')
		await page.goto(`apps/forms/${form.hash}/submit`)
		await submitAmount(page)

		const main = page.getByRole('main')
		await expect(main.locator('p.submission-message')).toHaveText(
			SUBMISSION_MESSAGE,
		)
		await expect(main.getByText('Waiting for a response …')).toBeVisible()
		await expect(main.locator('.result-message strong')).toHaveText('$1,800')
		await expect(main.getByText('Waiting for a response …')).toBeHidden()
		// Screen readers get the result as plain text
		await expect(
			page.locator('.hidden-visually[aria-live="polite"]'),
		).toHaveText('Saved. $1,800 left for Q4.')

		// One signed request with the answers
		expect(received).toHaveLength(1)
		const { headers, body } = received[0]
		expect(headers['x-nextcloud-forms-event']).toBe('submission.result')
		expect(headers['x-nextcloud-forms-signature']).toBe(
			'sha256=' + createHmac('sha256', SECRET).update(body).digest('hex'),
		)
		const payload = JSON.parse(body)
		expect(payload.form.id).toBe(form.id)
		expect(payload.answers).toEqual([
			expect.objectContaining({
				text: 'Amount',
				type: 'short',
				values: ['120.50'],
			}),
		])
	})

	test('HTML from the webhook is shown as text', async ({ page }) => {
		const form = await createFormWithWebhook(page.request, '/html')
		await page.goto(`apps/forms/${form.hash}/submit`)
		await submitAmount(page)

		const result = page.getByRole('main').locator('.result-message')
		await expect(result).toContainText('<script>alert(1)</script>')
		await expect(result).toContainText('<img src=x onerror=alert(2)>')
		await expect(result.locator('script, img')).toHaveCount(0)
	})

	for (const [path, confirmation] of [
		['/empty', 'Your response was processed.'],
		['/accepted', 'Your response is being processed.'],
	]) {
		test(`A webhook without a message is confirmed (${path})`, async ({
			page,
		}) => {
			const form = await createFormWithWebhook(page.request, path)
			await page.goto(`apps/forms/${form.hash}/submit`)
			await submitAmount(page)

			// Scoped to the visible result, the screen-reader live region repeats the text
			await expect(
				page.getByRole('main').locator('.result-message'),
			).toHaveText(confirmation)
		})
	}

	for (const path of ['/error', '/slow']) {
		test(`A failing webhook does not fail the submission (${path})`, async ({
			page,
		}) => {
			const form = await createFormWithWebhook(page.request, path)
			await page.goto(`apps/forms/${form.hash}/submit`)
			await submitAmount(page)

			const main = page.getByRole('main')
			await expect(main.locator('p.submission-message')).toHaveText(
				SUBMISSION_MESSAGE,
			)
			await expect(main.locator('.result-message')).toHaveText(
				'Your response was saved, but its processing could not be confirmed.',
				{ timeout: 10_000 },
			)

			const submissions = await api(
				page.request,
				'GET',
				`/forms/${form.id}/submissions`,
			)
			expect(submissions.submissions).toHaveLength(1)
		})
	}

	test('Anonymous respondents on a public link get the result', async ({
		page,
		browser,
		baseURL,
	}) => {
		const form = await createFormWithWebhook(page.request, '/ok')
		const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
			shareType: 3,
		})

		const anonymous = await browser.newPage({ storageState: undefined, baseURL })
		await anonymous.goto(`apps/forms/s/${share.shareWith}`)
		await submitAmount(anonymous)
		await expect(
			anonymous.getByRole('main').locator('.result-message strong'),
		).toHaveText('$1,800')
		await anonymous.close()

		expect(JSON.parse(received[0].body).submission.userId).toMatch(/^anon-user-/)
	})

	test('Nothing is called while the admin setting is off', async ({ page }) => {
		const form = await createFormWithWebhook(page.request, '/ok')
		await setFormsConfig('allowResultWebhook', false)
		try {
			await page.goto(`apps/forms/${form.hash}/submit`)
			await submitAmount(page)

			const main = page.getByRole('main')
			await expect(main.locator('p.submission-message')).toHaveText(
				SUBMISSION_MESSAGE,
			)
			await expect(main.getByText('Waiting for a response …')).toHaveCount(0)
			expect(received).toHaveLength(0)
		} finally {
			await setFormsConfig('allowResultWebhook', true)
		}
	})

	test('A 202 with a message shows it below the default thank you', async ({
		page,
	}) => {
		const form = await createFormWithWebhook(page.request, '/accepted-md', null)
		await page.goto(`apps/forms/${form.hash}/submit`)
		await submitAmount(page)

		const main = page.getByRole('main')
		await expect(main.locator('.empty-content__name')).toHaveText(
			'Thank you for completing the form!',
		)
		await expect(main.locator('.result-message strong')).toHaveText('checked')
	})

	test('Links from the webhook open without access to the form page', async ({
		page,
	}) => {
		const form = await createFormWithWebhook(page.request, '/link')
		await page.goto(`apps/forms/${form.hash}/submit`)
		await submitAmount(page)

		const link = page.getByRole('link', { name: 'budget sheet' })
		await expect(link).toHaveAttribute('href', 'https://sheets.example.com/q4')
		await expect(link).toHaveAttribute('target', '_blank')
		await expect(link).toHaveAttribute('rel', 'noopener noreferrer')
	})

	test('Editors see why a URL is refused and when the secret is removed', async ({
		page,
	}) => {
		const form = await createFormWithWebhook(page.request, '/ok')
		await openWebhookSettings(page, form.hash)
		await expect(page.getByText('A secret is set.')).toBeVisible()
		await expect(
			page.getByText(/answers are sent unencrypted over http/),
		).toBeVisible()

		await changeWebhookUrl(page, 'https://not-allowed.example/x')
		await expect(
			page.getByText(
				'The administrator does not allow webhooks to this host.',
			),
		).toBeVisible()

		// Moving to another allowed host removes the secret
		await changeWebhookUrl(page, 'http://localhost:1/x')
		await expect(page.getByText(/The secret was removed/)).toBeVisible()
		await expect(page.getByText('A secret is set.')).toHaveCount(0)
		const saved = await api(page.request, 'GET', `/forms/${form.id}`)
		expect(saved.resultWebhookSecretSet).toBe(false)
	})

	test('The test request shows failures and HTML as text', async ({ page }) => {
		const form = await createFormWithWebhook(page.request, '/error')
		await openWebhookSettings(page, form.hash)
		const sendTest = page.getByRole('button', { name: 'Send test request' })

		await sendTest.click()
		await expect(page.getByText('Test request failed')).toBeVisible()
		await expect(
			page.getByText('The webhook answered with HTTP status 500.'),
		).toBeVisible()

		await changeWebhookUrl(page, receiverUrl + '/html')
		await sendTest.click()
		const result = page.locator('.result-webhook__test-result')
		await expect(result).toContainText('<script>alert(1)</script>')
		await expect(result.locator('script, img')).toHaveCount(0)
	})

	test('A lost reply is fetched again without calling the webhook twice', async ({
		page,
	}) => {
		const form = await createFormWithWebhook(page.request, '/ok')
		let calls = 0
		await page.route(RESULT_URL, async (route) => {
			calls++
			if (calls === 1) {
				// The server handles the request, but its reply never reaches the browser
				await route.fetch()
				await route.abort('connectionreset')
				return
			}
			await route.continue()
		})
		await page.goto(`apps/forms/${form.hash}/submit`)
		await submitAmount(page)

		await expect(
			page.getByRole('main').locator('.result-message strong'),
		).toHaveText('$1,800')
		expect(calls).toBe(2)
		expect(received).toHaveLength(1)
	})

	test('The page retries while the server is still waiting', async ({ page }) => {
		const form = await createFormWithWebhook(page.request, '/ok')
		let calls = 0
		await page.route(RESULT_URL, async (route) => {
			calls++
			if (calls === 1) {
				await route.fulfill(
					ocsAnswer(202, { resultStatus: 'pending', resultMessage: null }),
				)
				return
			}
			await route.continue()
		})
		await page.goto(`apps/forms/${form.hash}/submit`)
		await submitAmount(page)

		await expect(
			page.getByRole('main').locator('.result-message strong'),
		).toHaveText('$1,800')
		expect(calls).toBe(2)
	})

	test('A refused result token is not retried', async ({ page }) => {
		const form = await createFormWithWebhook(page.request, '/ok')
		let calls = 0
		await page.route(RESULT_URL, async (route) => {
			calls++
			await route.fulfill(ocsAnswer(403, { message: 'Invalid result token' }))
		})
		await page.goto(`apps/forms/${form.hash}/submit`)
		await submitAmount(page)

		await expect(page.getByRole('main').locator('.result-message')).toHaveText(
			FAILED_TEXT,
		)
		// Longer than the first pause before a retry
		await page.waitForTimeout(1500)
		expect(calls).toBe(1)
	})

	test('The page gives up after a few attempts', async ({ page }) => {
		const form = await createFormWithWebhook(page.request, '/ok')
		let calls = 0
		await page.route(RESULT_URL, async (route) => {
			calls++
			await route.abort('connectionreset')
		})
		await page.goto(`apps/forms/${form.hash}/submit`)
		await submitAmount(page)

		await expect(page.getByRole('main').locator('.result-message')).toHaveText(
			FAILED_TEXT,
			{ timeout: 20_000 },
		)
		expect(calls).toBe(5)
	})
})

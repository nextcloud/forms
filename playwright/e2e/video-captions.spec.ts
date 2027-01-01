/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api, waitForApiResponse } from '../support/helpers.ts'
import { createMedia, sharePublicly } from '../support/media.ts'

const test = mergeTests(randomUserTest)

const CAPTIONS = Buffer.from(
	'WEBVTT\n\n00:00.000 --> 00:10.000\nWelcome to the park\n',
)

/**
 * Create a form with a content block that shows a shared video
 *
 * @param page the current page
 * @param captions the address of the captions of the video
 */
async function createVideoForm(page: Page, captions: string | null = null) {
	await page.goto('apps/forms')
	const url = await sharePublicly(
		page,
		'clip.webm',
		await createMedia(page, 'video'),
	)
	const form = await api(page.request, 'POST', '/forms')
	const question = await api(page.request, 'POST', `/forms/${form.id}/questions`, {
		type: 'content',
		text: 'The park',
	})
	await api(page.request, 'PATCH', `/forms/${form.id}/questions/${question.id}`, {
		keyValuePairs: {
			extraSettings: { media: { url, alt: 'A walk', captions } },
		},
	})
	const load = async () =>
		(
			await api(
				page.request,
				'GET',
				`/forms/${form.id}/questions/${question.id}`,
			)
		).extraSettings.media
	return { form, load }
}

/**
 * The texts of the captions the video shows once they are loaded
 *
 * @param page the current page
 */
function shownCaptions(page: Page) {
	return page.locator('video').evaluate((video: HTMLVideoElement) => {
		const [track] = video.textTracks
		return track?.mode === 'showing'
			? [...(track.cues ?? [])].map((cue) => (cue as VTTCue).text)
			: []
	})
}

test('Authors add captions to a shared video and hear about a wrong file', async ({
	page,
}) => {
	const captions = await sharePublicly(page, 'captions.vtt', CAPTIONS)
	const text = await sharePublicly(page, 'text.vtt', Buffer.from('No captions'))
	const { form, load } = await createVideoForm(page)
	await page.goto(`apps/forms/${form.hash}/edit`)
	const field = page.getByRole('textbox', { name: 'Address of the captions' })
	const error = page.getByText('The captions cannot be shown.')
	const enter = async (address: string) => {
		const saved = waitForApiResponse(page, 'PATCH')
		await field.fill(address)
		await field.press('Enter')
		await saved
	}
	await expect(error).toHaveCount(0)

	await enter('https://example.com/captions.vtt')
	await expect(error).toBeVisible()
	await enter(text)
	await expect(page.locator('track')).toHaveCount(1)
	await expect(error).toBeVisible()
	await expect(field).toHaveAccessibleDescription(/The captions cannot be shown/)

	await enter(captions)
	await expect(error).toHaveCount(0)
	await expect.poll(() => shownCaptions(page)).toEqual(['Welcome to the park'])
	expect((await load()).captions).toBe(captions)

	await enter('')
	await expect(page.locator('track')).toHaveCount(0)
	await expect(error).toHaveCount(0)
	expect((await load()).captions).toBeNull()
})

test('Respondents of public links and embedded forms get the captions', async ({
	page,
	browser,
	baseURL,
}) => {
	const captions = await sharePublicly(page, 'captions.vtt', CAPTIONS)
	const { form } = await createVideoForm(page, captions)
	const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 3,
	})
	await api(page.request, 'PATCH', `/forms/${form.id}/shares/${share.id}`, {
		keyValuePairs: { permissions: ['submit', 'embed'] },
	})
	await page.goto(`apps/forms/${form.hash}/submit`)
	await expect.poll(() => shownCaptions(page)).toEqual(['Welcome to the park'])

	const context = await browser.newContext({ baseURL })
	const guest = await context.newPage()
	for (const path of ['s', 'embed']) {
		await guest.goto(`apps/forms/${path}/${share.shareWith}`)
		await expect
			.poll(() => shownCaptions(guest))
			.toEqual(['Welcome to the park'])
	}
	await context.close()
})

test('Respondents do not request captions whose share is gone', async ({
	page,
	browser,
	baseURL,
}) => {
	const { form } = await createVideoForm(
		page,
		new URL('../index.php/s/RemovedShare123', baseURL).href,
	)
	const share = await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 3,
	})
	const context = await browser.newContext({ baseURL })
	const guest = await context.newPage()
	await guest.goto(`apps/forms/s/${share.shareWith}`)
	await expect(guest.locator('video')).toBeVisible()
	await expect(guest.locator('track')).toHaveCount(0)
	await context.close()
})

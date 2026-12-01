/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'
import type { FormSection } from '../support/sections/FormSection.ts'

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { test as topBarTest } from '../support/fixtures/topBar.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(
	randomUserTest,
	appNavigationTest,
	formTest,
	topBarTest,
	submitTest,
)

const PLAYER_HOSTS = /^https:\/\/(www\.youtube-nocookie\.com|player\.vimeo\.com)\//

/**
 * Add an image or video block and fill its fields.
 *
 * @param form the form section
 * @param type the block type
 * @param title the caption of the block
 * @param fields the values of the block's fields by label
 */
async function addBlock(
	form: FormSection,
	type: QuestionType.Image | QuestionType.Video,
	title: string,
	fields: Record<string, string>,
): Promise<void> {
	await form.addQuestion(type)
	const block = (await form.getQuestions()).at(-1)!
	await block.fillTitle(title)
	for (const [label, value] of Object.entries(fields)) {
		await block.fillMediaField(label, value)
	}
}

/**
 * Answer requests to the video players with an empty page and record them.
 *
 * @param page the page to watch
 * @return the addresses of all player requests made so far
 */
async function interceptPlayers(page: Page): Promise<string[]> {
	const requests: string[] = []
	await page.route(PLAYER_HOSTS, (route) => {
		requests.push(route.request().url())
		return route.fulfill({ contentType: 'text/html', body: '<html></html>' })
	})
	return requests
}

/**
 * Create a small PNG image or a one second WebM video in the browser.
 *
 * @param page the page to create the file in
 * @param kind the kind of file
 * @return the bytes of the file
 */
async function createMedia(page: Page, kind: 'image' | 'video'): Promise<Buffer> {
	const bytes = await page.evaluate(async (kind) => {
		const canvas = document.createElement('canvas')
		canvas.width = 64
		canvas.height = 48
		const context = canvas.getContext('2d')!
		context.fillStyle = '#0082c9'
		context.fillRect(0, 0, 64, 48)
		let blob: Blob
		if (kind === 'image') {
			blob = await new Promise<Blob>((resolve) => {
				canvas.toBlob((result) => resolve(result!), 'image/png')
			})
		} else {
			const recorder = new MediaRecorder(canvas.captureStream(10), {
				mimeType: 'video/webm',
			})
			const chunks: Blob[] = []
			recorder.ondataavailable = (event) => chunks.push(event.data)
			const stopped = new Promise((resolve) => {
				recorder.onstop = resolve
			})
			recorder.start()
			const timer = setInterval(() => context.fillRect(0, 0, 64, 48), 100)
			await new Promise((resolve) => setTimeout(resolve, 1000))
			recorder.stop()
			await stopped
			clearInterval(timer)
			blob = new Blob(chunks, { type: 'video/webm' })
		}
		return Array.from(new Uint8Array(await blob.arrayBuffer()))
	}, kind)
	return Buffer.from(bytes)
}

/**
 * Upload a file to the logged in user's files and share it by public link.
 *
 * @param page the page of the logged in user
 * @param name the file name
 * @param content the file content
 * @return the public link of the share
 */
async function sharePublicly(
	page: Page,
	name: string,
	content: Buffer,
): Promise<string> {
	const headers = { 'OCS-APIRequest': 'true', Accept: 'application/json' }
	const user = await page.request.get('../ocs/v2.php/cloud/user', { headers })
	const userId = (await user.json()).ocs.data.id
	const upload = await page.request.put(
		`../remote.php/dav/files/${encodeURIComponent(userId)}/${name}`,
		{ headers, data: content },
	)
	expect(upload.ok()).toBeTruthy()
	const share = await page.request.post(
		'../ocs/v2.php/apps/files_sharing/api/v1/shares',
		{
			headers,
			form: { path: `/${name}`, shareType: 3 },
		},
	)
	expect(share.ok()).toBeTruthy()
	return (await share.json()).ocs.data.url
}

test.describe('Image and video blocks', () => {
	test.beforeEach(async ({ page, appNavigation, form }) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Media blocks test form')
	})

	test('Shows an image stored on this Nextcloud', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const address = new URL('/core/img/favicon.png', page.url()).href
		await addBlock(form, QuestionType.Image, 'Our logo', {
			Address: address,
			'Description for screen readers': 'The logo',
		})

		const editorImage = page.getByRole('img', { name: 'The logo' })
		await expect(editorImage).toHaveAttribute('src', address)
		await expect(
			page.getByText('Only images shared publicly from this Nextcloud'),
		).toHaveCount(0)

		await topBar.toggleView(FormsView.View)
		const image = submitView
			.getQuestion('Our logo')
			.getByRole('img', { name: 'The logo' })
		await expect(image).toBeVisible()
		await expect
			.poll(() =>
				image.evaluate((element: HTMLImageElement) => element.naturalWidth),
			)
			.toBeGreaterThan(0)
	})

	test('Warns that an image on another site cannot be shown', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		await addBlock(form, QuestionType.Image, 'Elsewhere', {
			Address: 'https://example.org/picture.png',
			'Description for screen readers': 'A picture',
		})

		await expect(
			page.getByText('This image is on another site and will not be shown.'),
		).toBeVisible()
		await expect(page.getByRole('img', { name: 'A picture' })).toHaveCount(0)

		await topBar.toggleView(FormsView.View)
		const question = submitView.getQuestion('Elsewhere')
		await expect(question).toBeVisible()
		await expect(question.getByRole('img')).toHaveCount(0)
	})

	test('Explains which addresses each block can show', async ({ form }) => {
		await form.addQuestion(QuestionType.Image)
		await form.addQuestion(QuestionType.Video)
		const [image, video] = await form.getQuestions()

		await expect(
			image.section.getByRole('textbox', { name: 'Address' }),
		).toHaveAccessibleDescription(
			'Use the link of an image shared publicly from this Nextcloud.',
		)
		await expect(
			video.section.getByRole('textbox', { name: 'Address' }),
		).toHaveAccessibleDescription(
			/Videos shared publicly from this Nextcloud play directly in the form\./,
		)
	})

	test('Shows an image from a public share link', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const link = await sharePublicly(
			page,
			'picture.png',
			await createMedia(page, 'image'),
		)
		await addBlock(form, QuestionType.Image, 'Shared picture', {
			Address: link,
			'Description for screen readers': 'A blue square',
		})

		await topBar.toggleView(FormsView.View)
		const image = submitView
			.getQuestion('Shared picture')
			.getByRole('img', { name: 'A blue square' })
		await expect(image).toHaveAttribute('src', /\/s\/[A-Za-z0-9]+\/download$/)
		await expect
			.poll(() =>
				image.evaluate((element: HTMLImageElement) => element.naturalWidth),
			)
			.toBe(64)
	})

	test('Plays a video from a public share link without asking for consent', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const link = await sharePublicly(
			page,
			'clip.webm',
			await createMedia(page, 'video'),
		)
		await addBlock(form, QuestionType.Video, 'Shared clip', {
			Address: link,
			'Link text': 'Download the clip',
		})

		await topBar.toggleView(FormsView.View)
		const question = submitView.getQuestion('Shared clip')
		const video = question.locator('video')
		await expect(video).toHaveAttribute('src', /\/s\/[A-Za-z0-9]+\/download$/)
		await expect(video).toHaveAttribute('preload', 'metadata')
		await expect(video).toHaveAccessibleName('Download the clip')
		await expect
			.poll(() =>
				video.evaluate((element: HTMLVideoElement) => element.videoWidth),
			)
			.toBe(64)
		await expect(
			question.getByRole('button', { name: 'Play video' }),
		).toHaveCount(0)
		await expect(
			question.getByRole('link', { name: 'Download the clip' }),
		).toBeVisible()
	})

	test('Shows only the link when a video on this Nextcloud cannot be played', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		await addBlock(form, QuestionType.Video, 'Not a video', {
			Address: new URL('/core/img/favicon.png', page.url()).href,
			'Link text': 'Open the file',
		})

		await topBar.toggleView(FormsView.View)
		const question = submitView.getQuestion('Not a video')
		await expect(
			question.getByRole('link', { name: 'Open the file' }),
		).toBeVisible()
		await expect(question.locator('video')).toHaveCount(0)
	})

	const players = [
		{
			address: 'https://www.youtube.com/watch?v=rauSwYA9c0Y',
			provider: 'YouTube',
			player: 'https://www.youtube-nocookie.com/embed/rauSwYA9c0Y?autoplay=1',
		},
		{
			address: 'https://youtu.be/rauSwYA9c0Y?t=10',
			provider: 'YouTube',
			player: 'https://www.youtube-nocookie.com/embed/rauSwYA9c0Y?autoplay=1',
		},
		{
			address: 'https://m.youtube.com/shorts/rauSwYA9c0Y',
			provider: 'YouTube',
			player: 'https://www.youtube-nocookie.com/embed/rauSwYA9c0Y?autoplay=1',
		},
		{
			address: 'https://vimeo.com/76979871',
			provider: 'Vimeo',
			player: 'https://player.vimeo.com/video/76979871?dnt=1&autoplay=1',
		},
	]

	for (const { address, provider, player } of players) {
		test(`Loads the player for ${address} only after consent`, async ({
			page,
			form,
			topBar,
			submitView,
		}) => {
			const requests = await interceptPlayers(page)
			await addBlock(form, QuestionType.Video, 'Tour', {
				Address: address,
				'Link text': 'Watch the tour',
			})

			await topBar.toggleView(FormsView.View)
			const question = submitView.getQuestion('Tour')
			await expect(
				question.getByText(`This video is hosted by ${provider}.`),
			).toBeVisible()
			await expect(
				question.getByRole('link', { name: 'Watch the tour' }),
			).toHaveAttribute('href', address)
			await expect(question.locator('iframe')).toHaveCount(0)
			expect(requests).toEqual([])

			await question.getByRole('button', { name: 'Play video' }).click()

			await expect(question.locator('iframe')).toHaveAttribute('src', player)
			await expect.poll(() => requests).toEqual([player])
		})
	}

	test('Fits the consent notice on a 320 pixel wide screen', async ({
		page,
		form,
	}) => {
		await addBlock(form, QuestionType.Video, 'Tour', {
			Address: 'https://www.youtube.com/watch?v=rauSwYA9c0Y',
		})
		await page.setViewportSize({ width: 320, height: 800 })

		const notice = page.locator('.question-media__player')
		const playButton = notice.getByRole('button', { name: 'Play video' })
		await expect(playButton).toBeVisible()
		const box = (await notice.boundingBox())!
		const button = (await playButton.boundingBox())!
		expect(button.y).toBeGreaterThanOrEqual(box.y)
		expect(button.y + button.height).toBeLessThanOrEqual(box.y + box.height)
		expect(
			await notice.evaluate(
				(element) => element.scrollWidth <= element.clientWidth,
			),
		).toBe(true)
	})

	test('Shows any other video address as a link only', async ({
		form,
		topBar,
		submitView,
	}) => {
		await addBlock(form, QuestionType.Video, 'Recording', {
			Address: 'https://example.org/recording.mp4',
			'Link text': 'Download the recording',
		})

		await topBar.toggleView(FormsView.View)
		const question = submitView.getQuestion('Recording')
		await expect(
			question.getByRole('link', { name: 'Download the recording' }),
		).toHaveAttribute('href', 'https://example.org/recording.mp4')
		await expect(
			question.getByRole('button', { name: 'Play video' }),
		).toHaveCount(0)
		await expect(question.locator('iframe')).toHaveCount(0)
	})

	test('Jumps from a block to a later question', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		await addBlock(form, QuestionType.Image, 'Our logo', {
			Address: new URL('/core/img/favicon.png', page.url()).href,
		})
		for (const title of ['Skipped', 'Shown']) {
			await form.addQuestion(QuestionType.ShortAnswer)
			await (await form.getQuestions()).at(-1)!.fillTitle(title)
		}

		const block = page.getByRole('listitem', { name: 'Question number 1' })
		await block.getByRole('button', { name: 'Actions', exact: true }).click()
		await page
			.getByRole('checkbox', { name: 'Go to after this question' })
			.click({ force: true })
		await page.keyboard.press('Escape')
		const saved = page.waitForResponse(
			(response) =>
				response.request().method() === 'PATCH'
				&& response.url().includes('/questions/'),
		)
		await block.getByRole('combobox', { name: 'After question 1' }).click()
		await page
			.getByRole('option')
			.filter({ hasText: 'Question 3: Shown' })
			.click()
		await saved

		await topBar.toggleView(FormsView.View)
		await expect(submitView.getQuestion('Shown')).toBeVisible()
		await expect(submitView.getQuestion('Skipped')).toBeHidden()
	})

	test('Submits a form that contains image and video blocks', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		await interceptPlayers(page)
		await form.addQuestion(QuestionType.ShortAnswer)
		const [name] = await form.getQuestions()
		await name.fillTitle('Your name')
		await name.toggleRequired()
		await addBlock(form, QuestionType.Image, 'Our logo', {
			Address: new URL('/core/img/favicon.png', page.url()).href,
		})
		await addBlock(form, QuestionType.Video, 'Tour', {
			Address: 'https://www.youtube.com/watch?v=rauSwYA9c0Y',
		})

		await topBar.toggleView(FormsView.View)
		await submitView.fillText('Your name', 'Alice')
		await submitView.submit()

		await expect(submitView.successMessage).toBeVisible()
	})
})

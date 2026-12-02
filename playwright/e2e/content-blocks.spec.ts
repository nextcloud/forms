/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'
import type { FormSection } from '../support/sections/FormSection.ts'
import type { QuestionSection } from '../support/sections/QuestionSection.ts'

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { test as topBarTest } from '../support/fixtures/topBar.ts'
import { api } from '../support/helpers.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(
	randomUserTest,
	appNavigationTest,
	formTest,
	topBarTest,
	submitTest,
)

const ADDRESS = 'Address of an image, video or audio'

const PLAYER_HOSTS = /^https:\/\/(www\.youtube-nocookie\.com|player\.vimeo\.com)\//

/**
 * Add a content block and fill its fields, the address first.
 *
 * @param form the form section
 * @param title the title of the block
 * @param fields the values of the block's fields by label
 * @return the block
 */
async function addBlock(
	form: FormSection,
	title: string,
	fields: Record<string, string> = {},
): Promise<QuestionSection> {
	await form.addQuestion(QuestionType.Content)
	const block = (await form.getQuestions()).at(-1)!
	await block.fillTitle(title)
	for (const [label, value] of Object.entries(fields)) {
		await block.fillMediaField(label, value)
	}
	return block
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
 * @param type the type of file
 * @return the bytes of the file
 */
async function createMedia(page: Page, type: 'image' | 'video'): Promise<Buffer> {
	const bytes = await page.evaluate(async (type) => {
		const canvas = document.createElement('canvas')
		canvas.width = 64
		canvas.height = 48
		const context = canvas.getContext('2d')!
		context.fillStyle = '#0082c9'
		context.fillRect(0, 0, 64, 48)
		let blob: Blob
		if (type === 'image') {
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
	}, type)
	return Buffer.from(bytes)
}

/**
 * Create a half second 440 Hz tone as a WAV file.
 *
 * @return the bytes of the file
 */
function createAudio(): Buffer {
	const rate = 8000
	const samples = rate / 2
	const wav = Buffer.alloc(44 + samples * 2)
	wav.write('RIFF', 0)
	wav.writeUInt32LE(36 + samples * 2, 4)
	wav.write('WAVEfmt ', 8)
	wav.writeUInt32LE(16, 16)
	wav.writeUInt16LE(1, 20)
	wav.writeUInt16LE(1, 22)
	wav.writeUInt32LE(rate, 24)
	wav.writeUInt32LE(rate * 2, 28)
	wav.writeUInt16LE(2, 32)
	wav.writeUInt16LE(16, 34)
	wav.write('data', 36)
	wav.writeUInt32LE(samples * 2, 40)
	for (let i = 0; i < samples; i++) {
		wav.writeInt16LE(
			Math.round(Math.sin((2 * Math.PI * 440 * i) / rate) * 8000),
			44 + i * 2,
		)
	}
	return wav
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

test.describe('Content blocks', () => {
	test.beforeEach(async ({ page, appNavigation, form }) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Content blocks test form')
	})

	test('Lists the content block in the layout group of the menu', async ({
		page,
	}) => {
		await page.getByRole('button', { name: 'Add a question' }).click()
		const menu = page.getByRole('menu')
		await expect(menu.getByRole('menuitem', { name: 'Content' })).toBeVisible()
		const entries = await menu
			.locator('li')
			.evaluateAll((items) =>
				items.map((item) => item.textContent?.trim() ?? ''),
			)

		expect(entries.indexOf('Questions')).toBe(0)
		expect(entries.indexOf('Layout')).toBeGreaterThan(
			entries.indexOf('Short answer'),
		)
		expect(entries.indexOf('Content')).toBe(entries.indexOf('Layout') + 1)
		await expect(menu.getByRole('menuitem', { name: 'Layout' })).toHaveCount(0)
	})

	test('Shows a block with only a title and a description', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const block = await addBlock(form, 'Before you start')
		await block.fillDescription('Have your **ticket number** ready.')
		await block.section
			.getByRole('button', { name: 'Actions', exact: true })
			.click()
		await expect(
			page.getByRole('menuitemcheckbox', { name: 'Required' }),
		).toHaveCount(0)
		await expect(
			page.getByRole('textbox', { name: 'Technical name of the question' }),
		).toHaveCount(0)
		await page.keyboard.press('Escape')

		await topBar.toggleView(FormsView.View)
		const question = submitView.getQuestion('Before you start')
		await expect(question.getByText('ticket number')).toBeVisible()
		await expect(question.getByRole('img')).toHaveCount(0)
		await expect(question.getByRole('link')).toHaveCount(0)
	})

	test('Explains which addresses a block can show', async ({ form }) => {
		await form.addQuestion(QuestionType.Content)
		const [block] = await form.getQuestions()

		await expect(
			block.section.getByRole('textbox', { name: ADDRESS }),
		).toHaveAccessibleDescription(
			/Images, videos and audio shared publicly from this Nextcloud are shown in the form, YouTube and Vimeo videos once the respondent agrees\. Other addresses are shown as a link\./,
		)
		await expect(
			block.section
				.getByRole('group', {
					name: 'Image, video or audio of question number 1',
				})
				.getByRole('textbox', { name: ADDRESS }),
		).toBeVisible()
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
		const block = await addBlock(form, 'Shared picture', { [ADDRESS]: link })
		await block.fillMediaField('Description for screen readers', 'A blue square')
		await expect(
			block.section.getByRole('img', { name: 'A blue square' }),
		).toBeVisible()

		await topBar.toggleView(FormsView.View)
		const image = submitView
			.getQuestion('Shared picture')
			.getByRole('img', { name: 'A blue square' })
		await expect(image).toHaveAttribute(
			'src',
			/\/apps\/files_sharing\/publicpreview\/[A-Za-z0-9-]+\?x=1280&y=800&a=1$/,
		)
		await expect
			.poll(() =>
				image.evaluate((element: HTMLImageElement) => element.naturalWidth),
			)
			.toBe(64)
	})

	test('Links an image that can no longer be loaded', async ({
		page,
		submitView,
	}) => {
		const link = await sharePublicly(
			page,
			'removed.png',
			await createMedia(page, 'image'),
		)
		const created = await api(page.request, 'POST', '/forms')
		const block = await api(
			page.request,
			'POST',
			`/forms/${created.id}/questions`,
			{ type: 'content', text: 'Removed picture' },
		)
		await api(
			page.request,
			'PATCH',
			`/forms/${created.id}/questions/${block.id}`,
			{
				keyValuePairs: {
					extraSettings: {
						media: { url: link, alt: 'A removed picture' },
					},
				},
			},
		)
		const headers = { 'OCS-APIRequest': 'true', Accept: 'application/json' }
		const user = await page.request.get('../ocs/v2.php/cloud/user', { headers })
		const userId = (await user.json()).ocs.data.id
		const removal = await page.request.delete(
			`../remote.php/dav/files/${encodeURIComponent(userId)}/removed.png`,
			{ headers },
		)
		expect(removal.ok()).toBeTruthy()

		await page.goto(`apps/forms/${created.hash}/submit`)
		const question = submitView.getQuestion('Removed picture')
		await expect(
			question.getByRole('link', { name: 'A removed picture' }),
		).toHaveAttribute('href', link)
		await expect(question.getByRole('img')).toHaveCount(0)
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
		const block = await addBlock(form, 'Shared clip', { [ADDRESS]: link })
		await expect(block.section.locator('video')).toBeVisible()
		await expect(
			block.section.getByText(
				'Add a transcript of the video to the description',
			),
		).toBeVisible()
		await block.fillMediaField(
			'Description for screen readers',
			'Download the clip',
		)

		await topBar.toggleView(FormsView.View)
		const question = submitView.getQuestion('Shared clip')
		const video = question.locator('video')
		await expect(video).toHaveAttribute('src', /\/s\/[A-Za-z0-9-]+\/download$/)
		await expect(video).toHaveAttribute('preload', 'none')
		await expect(video).toHaveAccessibleName('Download the clip')
		await video.evaluate((element: HTMLVideoElement) => {
			element.muted = true
			return element.play()
		})
		await expect
			.poll(() =>
				video.evaluate((element: HTMLVideoElement) => element.videoWidth),
			)
			.toBe(64)
		await expect(
			question.getByRole('button', { name: 'Play video' }),
		).toHaveCount(0)
		await expect(question.getByRole('link')).toHaveCount(0)
	})

	test('Plays audio from a public share link and asks for a transcript', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const link = await sharePublicly(page, 'greeting.wav', createAudio())
		const block = await addBlock(form, 'Greeting', { [ADDRESS]: link })
		await expect(block.section.locator('audio')).toBeVisible()
		await expect(
			block.section.getByText(
				'Add a transcript of the audio to the description',
			),
		).toBeVisible()
		await block.fillMediaField(
			'Description for screen readers',
			'Download the greeting',
		)

		await topBar.toggleView(FormsView.View)
		const question = submitView.getQuestion('Greeting')
		const audio = question.locator('audio')
		await expect(audio).toHaveAttribute('src', /\/s\/[A-Za-z0-9-]+\/download$/)
		await expect(audio).toHaveAttribute('preload', 'none')
		await expect(audio).toHaveAccessibleName('Download the greeting')
		await audio.evaluate((element: HTMLAudioElement) => {
			element.muted = true
			return element.play()
		})
		await expect
			.poll(() =>
				audio.evaluate((element: HTMLAudioElement) => element.duration),
			)
			.toBeCloseTo(0.5, 1)
		await expect(question.getByRole('link')).toHaveCount(0)
		await expect(
			question.getByText('Add a transcript of the audio to the description'),
		).toHaveCount(0)
	})

	test('Shows any other address as a link only', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const document = await sharePublicly(
			page,
			'notes.txt',
			Buffer.from('Some notes'),
		)
		await addBlock(form, 'Elsewhere', {
			[ADDRESS]: 'https://example.org/picture.png',
			'Link text': 'A picture elsewhere',
		})
		await addBlock(form, 'Notes', {
			[ADDRESS]: document,
			'Link text': 'Read the notes',
		})

		await topBar.toggleView(FormsView.View)
		const elsewhere = submitView.getQuestion('Elsewhere')
		await expect(
			elsewhere.getByRole('link', { name: 'A picture elsewhere' }),
		).toHaveAttribute('href', 'https://example.org/picture.png')
		await expect(elsewhere.getByRole('img')).toHaveCount(0)
		const notes = submitView.getQuestion('Notes')
		await expect(
			notes.getByRole('link', { name: 'Read the notes' }),
		).toHaveAttribute('href', document)
		await expect(notes.locator('video, audio, img, iframe')).toHaveCount(0)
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
			const block = await addBlock(form, 'Tour', { [ADDRESS]: address })
			await expect(
				block.section.getByText(`This video is hosted by ${provider}.`),
			).toBeVisible()
			await block.fillMediaField('Link text', 'Watch the tour')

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
			await expect(question.locator('iframe')).toBeFocused()
			await expect.poll(() => requests).toEqual([player])
		})
	}

	test('Asks for consent again when a block hidden by a jump comes back', async ({
		page,
		submitView,
	}) => {
		await interceptPlayers(page)
		const created = await api(page.request, 'POST', '/forms')
		const tour = await api(
			page.request,
			'POST',
			`/forms/${created.id}/questions`,
			{ type: 'multiple_unique', text: 'Shall we show it?' },
		)
		const [, no] = await api(
			page.request,
			'POST',
			`/forms/${created.id}/questions/${tour.id}/options`,
			{ optionTexts: ['Yes', 'No'] },
		)
		await api(
			page.request,
			'PATCH',
			`/forms/${created.id}/questions/${tour.id}`,
			{
				keyValuePairs: {
					extraSettings: { goTo: [{ optionId: no.id, target: 'submit' }] },
				},
			},
		)
		const block = await api(
			page.request,
			'POST',
			`/forms/${created.id}/questions`,
			{ type: 'content', text: 'Exhibition clip' },
		)
		await api(
			page.request,
			'PATCH',
			`/forms/${created.id}/questions/${block.id}`,
			{
				keyValuePairs: {
					extraSettings: {
						media: {
							url: 'https://www.youtube.com/watch?v=rauSwYA9c0Y',
						},
					},
				},
			},
		)
		await page.goto(`apps/forms/${created.hash}/submit`)

		await submitView.checkRadio('Shall we show it?', 'Yes')
		const question = submitView.getQuestion('Exhibition clip')
		await question.getByRole('button', { name: 'Play video' }).click()
		await expect(question.locator('iframe')).toHaveCount(1)
		await submitView.checkRadio('Shall we show it?', 'No')
		await expect(question).toBeHidden()
		await submitView.checkRadio('Shall we show it?', 'Yes')

		await expect(
			question.getByRole('button', { name: 'Play video' }),
		).toBeVisible()
		await expect(question.locator('iframe')).toHaveCount(0)
	})

	test('Fits the consent notice on a 320 pixel wide screen', async ({
		page,
		form,
	}) => {
		const block = await addBlock(form, 'Tour', {
			[ADDRESS]: 'https://www.youtube.com/watch?v=rauSwYA9c0Y',
		})
		await page.setViewportSize({ width: 320, height: 800 })

		const notice = block.section.locator('.question-media__player')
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

	test('Jumps from a block to a later question', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		await addBlock(form, 'Welcome')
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

	test('Submits a form with content blocks and leaves them out of the summary', async ({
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
		await addBlock(form, 'Before you start')
		await addBlock(form, 'Tour', {
			[ADDRESS]: 'https://www.youtube.com/watch?v=rauSwYA9c0Y',
		})

		await topBar.toggleView(FormsView.View)
		await submitView.fillText('Your name', 'Alice')
		await submitView.submit()
		await expect(submitView.successMessage).toBeVisible()

		await topBar.toggleView(FormsView.Results)
		await expect(page.getByText('Alice')).toBeVisible()
		await expect(page.getByRole('heading', { name: 'Your name' })).toBeVisible()
		await expect(page.getByText('Before you start')).toHaveCount(0)
		await expect(page.getByText('Tour', { exact: true })).toHaveCount(0)
	})
})

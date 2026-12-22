/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Request } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { test as topBarTest } from '../support/fixtures/topBar.ts'
import {
	createAudio,
	createMedia,
	setSharePermissions,
	sharePublicly,
} from '../support/media.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(
	randomUserTest,
	appNavigationTest,
	formTest,
	topBarTest,
	submitTest,
)

const ADD_MEDIA = 'Add image, video or audio'
const ADDRESS = 'Address of an image, video or audio'

test.describe('Media on questions', () => {
	test.beforeEach(async ({ page, appNavigation, form }) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Question media test form')
	})

	test('Shows an image below the description of a question and in the summary', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const link = await sharePublicly(
			page,
			'scene.png',
			await createMedia(page, 'image'),
		)
		await form.addQuestion(QuestionType.ShortAnswer)
		const [question] = await form.getQuestions()
		await question.fillTitle('What do you see?')
		await question.fillDescription('Look at the picture first.')
		await expect(
			question.section.getByRole('textbox', { name: ADDRESS }),
		).toHaveCount(0)

		await question.openActionsMenu()
		await page.getByRole('button', { name: ADD_MEDIA }).click()
		const address = question.section.getByRole('textbox', { name: ADDRESS })
		await expect(address).toBeFocused()
		let saves = 0
		const countSave = (request: Request) => {
			if (request.method() === 'PATCH') {
				saves++
			}
		}
		page.on('request', countSave)
		await address.fill(link.slice(0, -2))
		await page.waitForTimeout(2000)
		page.off('request', countSave)
		expect(saves).toBe(0)
		const typedSave = await page.waitForResponse(
			(response) => response.request().method() === 'PATCH',
		)
		expect(
			typedSave.request().postDataJSON().keyValuePairs.extraSettings.media.url,
		).toBe(link.slice(0, -2))
		await question.fillMediaField(ADDRESS, link)
		await question.fillMediaField(
			'Description for screen readers',
			'A blue square',
		)
		await expect(
			question.section.getByRole('img', { name: 'A blue square' }),
		).toBeVisible()
		await question.openActionsMenu()
		await expect(page.getByRole('button', { name: ADD_MEDIA })).toHaveCount(0)
		await page.keyboard.press('Escape')

		await topBar.toggleView(FormsView.View)
		const shown = submitView.getQuestion('What do you see?')
		const image = shown.getByRole('img', { name: 'A blue square' })
		await expect(image).toHaveAttribute(
			'src',
			/\/apps\/files_sharing\/publicpreview\/[A-Za-z0-9-]+\?x=1280&y=800&a=1$/,
		)
		expect(
			await shown.evaluate((item) => {
				const [description, picture, input] = [
					'.question__header__description__output',
					'img',
					'input',
				].map((selector) => item.querySelector(selector)!)
				return (
					!!(
						description.compareDocumentPosition(picture)
						& Node.DOCUMENT_POSITION_FOLLOWING
					)
					&& !!(
						picture.compareDocumentPosition(input)
						& Node.DOCUMENT_POSITION_FOLLOWING
					)
				)
			}),
		).toBe(true)
		await expect(shown.getByRole('textbox')).toHaveAccessibleDescription(
			/^Look at the picture first\.\s*A blue square$/,
		)
		await submitView.fillText('What do you see?', 'A square')
		await submitView.submit()
		await expect(submitView.successMessage).toBeVisible()

		await topBar.toggleView(FormsView.Results)
		await expect(page.getByRole('img', { name: 'A blue square' })).toBeVisible()
	})

	test('Plays audio attached to a choice question', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const link = await sharePublicly(page, 'note.wav', createAudio())
		await form.addQuestion(QuestionType.Checkboxes)
		const [question] = await form.getQuestions()
		await question.fillTitle('Which instrument is it?')
		await question.addAnswer('Piano')
		await question.openActionsMenu()
		await page.getByRole('button', { name: ADD_MEDIA }).click()
		await question.fillMediaField(ADDRESS, link)
		await question.fillMediaField(
			'Description for screen readers',
			'Download the note',
		)
		await expect(
			question.section.getByText(
				'Add a transcript of the audio to the description',
			),
		).toBeVisible()

		await topBar.toggleView(FormsView.View)
		const shown = submitView.getQuestion('Which instrument is it?')
		await expect(shown.locator('audio')).toHaveAccessibleName(
			'Download the note',
		)
		await expect(shown.getByRole('checkbox', { name: 'Piano' })).toBeVisible()
	})

	test('Warns about a share link that allows editing the file', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const image = await createMedia(page, 'image')
		const editableLink = await sharePublicly(page, 'editable.png', image, 3)
		const readOnlyLink = await sharePublicly(page, 'read-only.png', image)
		await form.addQuestion(QuestionType.ShortAnswer)
		const [question] = await form.getQuestions()
		await question.fillTitle('What do you see?')
		await question.openActionsMenu()
		await page.getByRole('button', { name: ADD_MEDIA }).click()
		const warning = question.section.getByRole('alert').filter({
			hasText: 'can use this share link to change or delete the file',
		})

		await question.fillMediaField(ADDRESS, editableLink)
		await question.fillMediaField(
			'Description for screen readers',
			'A blue square',
		)
		await expect(warning).toBeVisible()
		await expect(
			question.section.getByRole('img', { name: 'A blue square' }),
		).toBeVisible()

		await topBar.toggleView(FormsView.View)
		await expect(
			submitView
				.getQuestion('What do you see?')
				.getByRole('img', { name: 'A blue square' }),
		).toBeVisible()
		await expect(page.getByRole('alert')).toHaveCount(0)

		await topBar.toggleView(FormsView.Edit)
		await question.fillMediaField(ADDRESS, readOnlyLink)
		await expect(
			question.section.getByRole('img', { name: 'A blue square' }),
		).toBeVisible()
		await expect(warning).toHaveCount(0)

		await setSharePermissions(page, 'read-only.png', 3)
		await page.reload()
		await expect(warning).toBeVisible()
		await setSharePermissions(page, 'read-only.png', 1)
		await page.reload()
		await expect(
			question.section.getByRole('img', { name: 'A blue square' }),
		).toBeVisible()
		await expect(warning).toHaveCount(0)
	})

	test('Removes the image, video or audio item of a question', async ({
		page,
		form,
	}) => {
		await form.addQuestion(QuestionType.ShortAnswer)
		const [question] = await form.getQuestions()
		await question.fillTitle('Where is it?')
		await question.openActionsMenu()
		await page.getByRole('button', { name: ADD_MEDIA }).click()
		await question.fillMediaField(ADDRESS, 'https://example.com/map')

		await question.openActionsMenu()
		const saved = page.waitForResponse(
			(response) =>
				response.request().method() === 'PATCH'
				&& response.url().includes('/questions/'),
		)
		await page
			.getByRole('button', { name: 'Remove image, video or audio' })
			.click()
		expect((await saved).request().postDataJSON()).toEqual({
			keyValuePairs: { extraSettings: { media: null } },
		})
		await expect(
			question.section.getByRole('textbox', { name: ADDRESS }),
		).toHaveCount(0)
		await expect(
			question.section.getByRole('button', { name: 'Actions', exact: true }),
		).toBeFocused()

		await page.reload()
		const reloaded = page.getByRole('listitem', { name: 'Question number 1' })
		await expect(
			reloaded.getByRole('textbox', { name: 'Title of question number 1' }),
		).toHaveValue('Where is it?')
		await expect(reloaded.getByRole('textbox', { name: ADDRESS })).toHaveCount(0)
		await reloaded.getByRole('button', { name: 'Actions', exact: true }).click()
		await expect(page.getByRole('button', { name: ADD_MEDIA })).toBeVisible()
	})

	test('Offers no extra media action on a content block', async ({
		page,
		form,
	}) => {
		await form.addQuestion(QuestionType.Content)
		const [block] = await form.getQuestions()
		await expect(
			block.section.getByRole('textbox', { name: ADDRESS }),
		).toBeVisible()
		await block.openActionsMenu()
		await expect(page.getByRole('button', { name: ADD_MEDIA })).toHaveCount(0)
	})
})

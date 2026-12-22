/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as submitTest } from '../support/fixtures/submit.ts'
import { test as topBarTest } from '../support/fixtures/topBar.ts'
import { api } from '../support/helpers.ts'
import { createMedia, setSharePermissions, sharePublicly } from '../support/media.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(
	randomUserTest,
	appNavigationTest,
	formTest,
	topBarTest,
	submitTest,
)

const ADDRESS = 'Address of an image'

test.describe('Images on choice options', () => {
	test.beforeEach(async ({ page, appNavigation, form }) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Option images test form')
	})

	test('Shows the image of an option to respondents and in the summary', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const link = await sharePublicly(
			page,
			'cat.png',
			await createMedia(page, 'image'),
		)
		await form.addQuestion(QuestionType.RadioButtons)
		const [question] = await form.getQuestions()
		await question.fillTitle('Which pet?')
		await question.addAnswer('Cat')
		await question.addAnswer('Dog')

		await question.section
			.getByRole('button', { name: 'Image for option 1' })
			.click()
		await expect(
			question.section.getByRole('textbox', { name: ADDRESS }),
		).toBeFocused()
		await question.fillMediaField(ADDRESS, link)
		await question.fillMediaField(
			'Description for screen readers',
			'A blue square',
		)
		await expect(
			question.section.getByRole('img', { name: 'A blue square' }),
		).toBeVisible()
		await expect(
			question.section.getByRole('button', {
				name: 'Image for option 2',
			}),
		).toBeVisible()

		await topBar.toggleView(FormsView.View)
		const shown = submitView.getQuestion('Which pet?')
		await expect(
			shown.getByRole('img', { name: 'A blue square' }),
		).toHaveAttribute(
			'src',
			/\/apps\/files_sharing\/publicpreview\/[A-Za-z0-9-]+\?x=640&y=400&a=1$/,
		)
		await expect(
			shown.getByRole('radio', { name: 'Cat A blue square', exact: true }),
		).toBeVisible()
		await expect(
			shown.getByRole('radio', { name: 'Dog', exact: true }),
		).toBeVisible()
		await submitView.checkRadio('Which pet?', /^Cat/)
		await submitView.submit()
		await expect(submitView.successMessage).toBeVisible()

		await topBar.toggleView(FormsView.Results)
		await expect(page.getByRole('img', { name: 'A blue square' })).toBeVisible()

		await topBar.toggleView(FormsView.Edit)
		await page.reload()
		const saved = page
			.getByRole('listitem', { name: 'Question number 1' })
			.getByRole('group', { name: 'Image of option 1' })
		const address = saved.getByRole('textbox', { name: ADDRESS })
		await address.fill('')
		await expect(address).toBeFocused()
		await address.fill(link)
		await expect(
			saved.getByRole('textbox', { name: 'Description for screen readers' }),
		).toHaveValue('A blue square')
	})

	test('Warns about an option image whose share link allows editing the file', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		const image = await createMedia(page, 'image')
		const editableLink = await sharePublicly(page, 'editable.png', image, 3)
		const readOnlyLink = await sharePublicly(page, 'read-only.png', image)
		await form.addQuestion(QuestionType.RadioButtons)
		const [question] = await form.getQuestions()
		await question.fillTitle('Which pet?')
		await question.addAnswer('Cat')
		await question.section
			.getByRole('button', { name: 'Image for option 1' })
			.click()
		const warning = question.section.getByRole('alert').filter({
			hasText: 'can use this share link to change or delete the file',
		})

		await question.fillMediaField(ADDRESS, editableLink)
		await question.fillMediaField(
			'Description for screen readers',
			'A blue square',
		)
		await expect(warning).toBeVisible()

		await topBar.toggleView(FormsView.View)
		await expect(
			submitView
				.getQuestion('Which pet?')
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
	})

	test('Warns about an address that is not a shared image and removes it', async ({
		page,
		form,
		topBar,
		submitView,
	}) => {
		await form.addQuestion(QuestionType.Checkboxes)
		const [question] = await form.getQuestions()
		await question.fillTitle('Where is it?')
		await question.addAnswer('Here')

		await question.section
			.getByRole('button', { name: 'Image for option 1' })
			.click()
		await expect(
			question.section.getByRole('button', {
				name: 'Image for option 1',
				pressed: true,
			}),
		).toBeVisible()
		await question.fillMediaField(ADDRESS, 'https://example.com/map.png')
		await expect(
			question.section.getByText(
				'This address is not an image shared publicly from this instance',
			),
		).toBeVisible()

		await topBar.toggleView(FormsView.View)
		await expect(
			submitView.getQuestion('Where is it?').getByRole('img'),
		).toHaveCount(0)
		await topBar.toggleView(FormsView.Edit)

		const saved = page.waitForResponse(
			(response) =>
				response.request().method() === 'PATCH'
				&& response.url().includes('/options/'),
		)
		await question.section
			.getByRole('button', { name: 'Image for option 1' })
			.click()
		expect((await saved).request().postDataJSON()).toEqual({
			keyValuePairs: { media: null },
		})
		await expect(
			question.section.getByRole('textbox', { name: ADDRESS }),
		).toHaveCount(0)
		const toggle = question.section.getByRole('button', {
			name: 'Image for option 1',
		})
		await expect(toggle).toBeFocused()
		await expect(toggle).toHaveAttribute('aria-pressed', 'false')

		await page.reload()
		const reloaded = page.getByRole('listitem', { name: 'Question number 1' })
		await expect(reloaded.getByRole('textbox', { name: ADDRESS })).toHaveCount(0)
	})

	for (const view of ['s', 'embed'] as const) {
		test(`Shows the image of an option on ${view === 's' ? 'a public link' : 'an embedded form'}`, async ({
			page,
			browser,
			baseURL,
		}) => {
			const link = await sharePublicly(
				page,
				`${view}.png`,
				await createMedia(page, 'image'),
				3,
			)
			const form = await api(page.request, 'POST', '/forms')
			const question = await api(
				page.request,
				'POST',
				`/forms/${form.id}/questions`,
				{
					type: 'multiple_unique',
					text: 'Which pet?',
				},
			)
			const [cat, dog] = await api(
				page.request,
				'POST',
				`/forms/${form.id}/questions/${question.id}/options`,
				{ optionTexts: ['Cat', 'Dog'] },
			)
			await api(
				page.request,
				'PATCH',
				`/forms/${form.id}/questions/${question.id}/options/${cat.id}`,
				{
					keyValuePairs: { media: { url: link, alt: 'A blue square' } },
				},
			)
			await api(
				page.request,
				'PATCH',
				`/forms/${form.id}/questions/${question.id}/options/${dog.id}`,
				{
					keyValuePairs: {
						media: {
							url: 'https://intranet.example/dog.png',
							alt: null,
						},
					},
				},
			)
			const share = await api(
				page.request,
				'POST',
				`/forms/${form.id}/shares`,
				{
					shareType: 3,
					permissions: ['submit', 'embed'],
				},
			)

			const respondent = await browser.newPage({
				storageState: undefined,
				baseURL,
			})
			await respondent.goto(`apps/forms/${view}/${share.shareWith}`)
			await expect(
				respondent.getByRole('radio', {
					name: 'Cat A blue square',
					exact: true,
				}),
			).toBeVisible()
			await expect(
				respondent.getByRole('img', { name: 'A blue square' }),
			).toBeVisible()
			expect(await respondent.content()).not.toContain('intranet.example')
			await expect(respondent.getByRole('alert')).toHaveCount(0)
			const formState = await respondent
				.locator('#initial-state-forms-form')
				.inputValue()
			expect(atob(formState)).not.toContain('"editable"')
			await respondent.close()
		})
	}
})

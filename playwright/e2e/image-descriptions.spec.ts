/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api } from '../support/helpers.ts'
import { createMedia, sharePublicly } from '../support/media.ts'

const test = mergeTests(randomUserTest)

const HINT =
	'Describe the image for people who cannot see it, or mark it as decorative.'

test('The editor asks for a description of each image until it has one or is decorative', async ({
	page,
}) => {
	await page.goto('apps/forms')
	const url = await sharePublicly(
		page,
		'scene.png',
		await createMedia(page, 'image'),
	)
	const form = await api(page.request, 'POST', '/forms')
	const path = `/forms/${form.id}`
	await api(page.request, 'PATCH', path, {
		keyValuePairs: { title: 'Park survey', headerImage: { url, alt: null } },
	})
	const question = await api(page.request, 'POST', `${path}/questions`, {
		type: 'multiple',
		text: 'What do you see?',
	})
	const questionPath = `${path}/questions/${question.id}`
	await api(page.request, 'PATCH', questionPath, {
		keyValuePairs: { extraSettings: { media: { url, alt: null } } },
	})
	const [option] = await api(page.request, 'POST', `${questionPath}/options`, {
		optionTexts: ['Trees'],
	})
	await api(page.request, 'PATCH', `${questionPath}/options/${option.id}`, {
		keyValuePairs: { media: { url, alt: null } },
	})
	await page.goto(`apps/forms/${form.hash}/edit`)

	const stored = async () => {
		const { headerImage, questions } = await api(page.request, 'GET', path)
		return [
			headerImage.alt,
			questions[0].extraSettings.media.alt,
			questions[0].options[0].media.alt,
		]
	}
	const check = async (group: Locator) => {
		const field = group.getByRole('textbox', {
			name: 'Description for screen readers',
		})
		const decorative = group.getByRole('checkbox', {
			name: 'The image is only decorative',
		})
		await expect(field).toHaveAccessibleDescription(HINT)
		await decorative.press('Space')
		await expect(decorative).toBeChecked()
		await expect(field).toBeDisabled()
		await expect(group.getByText(HINT)).toHaveCount(0)
	}

	await check(
		page.getByRole('group', {
			name: 'Image, video or audio of question number 1',
		}),
	)
	await check(page.getByRole('group', { name: 'Image of option 1' }))

	const headerHint = page.getByText('The header image has no description')
	await expect(headerHint).toBeVisible()
	await page.getByRole('button', { name: 'Alt text' }).click()
	const dialog = page.getByRole('dialog', { name: 'Alt text' })
	await check(dialog)
	await dialog.getByRole('button', { name: 'Save' }).click()
	await expect(headerHint).toBeHidden()
	await expect.poll(stored).toEqual(['', '', ''])

	await page.reload()
	const option1 = page.getByRole('group', { name: 'Image of option 1' })
	const decorative = option1.getByRole('checkbox')
	await expect(decorative).toBeChecked()
	await decorative.press('Space')
	await option1
		.getByRole('textbox', { name: 'Description for screen readers' })
		.fill('Two old trees')
	await expect(option1.getByText(HINT)).toHaveCount(0)
	await expect.poll(stored).toEqual(['', '', 'Two old trees'])
})

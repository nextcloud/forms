/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest)

interface FormFile {
	formatVersion: string
	form: {
		title: string
		questions: { text: string; options: { text: string }[] }[]
		[key: string]: unknown
	}
}

/**
 * Choose a file with an action that opens the file picker.
 *
 * @param page The page.
 * @param content The content of the file.
 * @param open Opens the file picker.
 */
async function chooseFile(
	page: Page,
	content: object,
	open: () => Promise<void>,
): Promise<void> {
	const fileChooser = page.waitForEvent('filechooser')
	await open()
	await (
		await fileChooser
	).setFiles({
		name: 'pets.form.json',
		mimeType: 'application/json',
		buffer: Buffer.from(JSON.stringify(content)),
	})
}

/**
 * Download a form file.
 *
 * @param page The page.
 * @param start Starts the download.
 * @return The file.
 */
async function download(page: Page, start: () => Promise<void>): Promise<FormFile> {
	const downloading = page.waitForEvent('download')
	await start()
	return JSON.parse(await readFile(await (await downloading).path(), 'utf8'))
}

/**
 * @param page The page.
 * @param number The position of the question.
 * @return The field with its title in the editor.
 */
function questionTitle(page: Page, number: number): Locator {
	return page.getByRole('textbox', { name: `Title of question number ${number}` })
}

let file: FormFile
let dialog: Locator
let apply: Locator

test.beforeEach(async ({ page, appNavigation, form }) => {
	await page.goto('apps/forms')
	await page.waitForURL(/apps\/forms\/$/)
	await chooseFile(
		page,
		{
			formatVersion: '1.0',
			form: {
				title: 'Pets',
				submitMultiple: true,
				questions: [
					{ type: 'short', text: 'Your name?' },
					{
						type: 'multiple_unique',
						text: 'Which pet?',
						options: [{ text: 'Cat' }, { text: 'Dog' }],
					},
				],
			},
		},
		() => page.getByRole('button', { name: 'Import form' }).click(),
	)
	await expect(form.titleField).toHaveValue('Pets')
	file = await download(page, () =>
		appNavigation.clickFormAction('Pets', 'Export form'),
	)
	dialog = page.getByRole('dialog', { name: 'Update form from file' })
	apply = dialog.getByRole('button', { name: 'Update form', exact: true })
})

test('Update the open form', async ({ page, appNavigation, form }) => {
	file.form.title = 'Animals'
	file.form.isAnonymous = true
	file.form.questions[0].text = 'Your full name?'
	file.form.questions[1].options.push({ text: 'Bird' })
	await chooseFile(page, file, () =>
		appNavigation.clickFormAction('Pets', 'Update from file'),
	)

	await expect(
		dialog.getByRole('list', { name: 'Questions' }).getByRole('listitem'),
	).toHaveText(['1 changed'])
	await expect(
		dialog.getByRole('list', { name: 'Answer options' }).getByRole('listitem'),
	).toHaveText(['1 added'])
	await expect(
		dialog
			.getByRole('list', { name: 'Changed form settings' })
			.getByRole('listitem'),
	).toHaveText(['Title', 'Store responses anonymously'])
	await expect(dialog.getByText('New responses are anonymous.')).toBeVisible()
	await expect(dialog.getByRole('checkbox')).toHaveCount(0)
	await expect(form.titleField).toHaveValue('Pets')
	await apply.click()

	await expect(dialog).toBeHidden()
	await expect(form.titleField).toHaveValue('Animals')
	await expect(appNavigation.getOwnForm('Animals')).toBeVisible()
	await expect(questionTitle(page, 1)).toHaveValue('Your full name?')
	await expect(
		page.getByRole('textbox', { name: 'The text of option 3' }),
	).toHaveValue('Bird')
})

test('Removals need a confirmation and can be taken back', async ({
	page,
	appNavigation,
}) => {
	const { questions } = file.form
	await chooseFile(page, { ...file, form: { ...file.form, questions: [] } }, () =>
		appNavigation.clickFormAction('Pets', 'Update from file'),
	)

	await expect(
		dialog
			.getByRole('list', { name: 'Removed questions' })
			.getByRole('listitem'),
	).toHaveText(['Your name?', 'Which pet?'])
	await expect(apply).toBeDisabled()
	const backup = await download(page, () =>
		dialog.getByRole('button', { name: 'Download current version' }).click(),
	)
	expect(backup.form.questions).toEqual(questions)
	await dialog
		.getByRole('checkbox', { name: 'Remove the listed questions' })
		.check({ force: true })
	await apply.click()
	await expect(dialog).toBeHidden()
	await expect(questionTitle(page, 1)).toBeHidden()

	await chooseFile(page, backup, () =>
		appNavigation.clickFormAction('Pets', 'Update from file'),
	)
	await expect(
		dialog.getByRole('list', { name: 'Questions' }).getByRole('listitem'),
	).toHaveText(['2 restored with their answers'])
	await apply.click()
	await expect(questionTitle(page, 2)).toHaveValue('Which pet?')
})

test('A change after the preview shows a new preview', async ({
	page,
	appNavigation,
	form,
}) => {
	file.form.questions[0].text = 'Your full name?'
	await chooseFile(page, file, () =>
		appNavigation.clickFormAction('Pets', 'Update from file'),
	)
	await expect(apply).toBeEnabled()
	await page.evaluate(async () => {
		const { token } = await (await fetch('/index.php/csrftoken')).json()
		const url = '/ocs/v2.php/apps/forms/api/v3/forms'
		const headers = {
			'Content-Type': 'application/json',
			Accept: 'application/json',
			'OCS-APIRequest': 'true',
			requesttoken: token,
		}
		const { ocs } = await (await fetch(url, { headers })).json()
		await fetch(`${url}/${ocs.data[0].id}`, {
			method: 'PATCH',
			headers,
			body: JSON.stringify({ keyValuePairs: { title: 'Changed' } }),
		})
	})

	await apply.click()

	await expect(dialog.getByText('The form has changed.')).toBeVisible()
	await expect(
		dialog
			.getByRole('list', { name: 'Changed form settings' })
			.getByRole('listitem'),
	).toContainText(['Title'])
	await apply.click()
	await expect(dialog).toBeHidden()
	await expect(form.titleField).toHaveValue('Pets')
	await expect(questionTitle(page, 1)).toHaveValue('Your full name?')
})

test('Cancelling, an unchanged file and a refused file change nothing', async ({
	page,
	appNavigation,
}) => {
	const choose = (content: object) =>
		chooseFile(page, content, () =>
			appNavigation.clickFormAction('Pets', 'Update from file'),
		)
	await choose(file)
	await expect(
		dialog.getByText('The form already matches the file.'),
	).toBeVisible()
	await expect(apply).toHaveCount(0)
	await dialog.getByRole('button', { name: 'Close' }).last().click()

	await choose({ ...file, form: { ...file.form, title: 'Animals' } })
	await dialog.getByRole('button', { name: 'Cancel' }).click()
	await expect(dialog).toBeHidden()

	const [first, ...others] = file.form.questions
	await choose({
		...file,
		form: { ...file.form, questions: [{ ...first, type: 'long' }, ...others] },
	})
	await expect(
		page.getByText('The form file is invalid at "form.questions[0].type"'),
	).toBeVisible()
	await expect(appNavigation.getOwnForm('Pets')).toBeVisible()
	await expect(questionTitle(page, 1)).toHaveValue('Your name?')
})

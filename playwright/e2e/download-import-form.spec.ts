/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { runOcc } from '@nextcloud/e2e-test-server/docker'
import { expect, mergeTests } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest)

/**
 * @param form The settings that differ from the default file.
 * @param formatVersion The version of the format.
 * @return A form file with one question.
 */
function formFile(form: object = {}, formatVersion = '1.0'): object {
	return {
		formatVersion,
		form: {
			title: 'Pets',
			questions: [
				{
					type: 'multiple',
					text: 'Which pets?',
					options: [{ text: 'Cat' }, { text: 'Dog' }],
				},
			],
			...form,
		},
	}
}

/**
 * Hold back the answer to the next import.
 *
 * @param page The page.
 * @param fails Whether the import fails.
 * @return A function that lets the import continue.
 */
async function holdImport(page: Page, fails: boolean): Promise<() => void> {
	let release = () => {}
	const released = new Promise<void>((resolve) => {
		release = resolve
	})
	await page.route(
		'**/api/v3/forms/import',
		async (route) => {
			await released
			await (fails ? route.fulfill({ status: 500 }) : route.continue())
		},
		{ times: 1 },
	)
	return release
}

/**
 * Choose a file for the import.
 *
 * @param page The page.
 * @param content The content of the file.
 */
async function chooseFile(page: Page, content: object | string): Promise<void> {
	const fileChooser = page.waitForEvent('filechooser')
	await page.getByRole('button', { name: 'Import form' }).click()
	await (
		await fileChooser
	).setFiles({
		name: 'pets.form.json',
		mimeType: 'application/json',
		buffer: Buffer.from(
			typeof content === 'string' ? content : JSON.stringify(content),
		),
	})
}

test.beforeEach(async ({ page }) => {
	await page.goto('apps/forms')
	await page.waitForURL(/apps\/forms\/$/)
})

test('Export a form and import the file', async ({ page, appNavigation, form }) => {
	await appNavigation.clickNewForm()
	await form.fillTitle('Über pets')
	await form.addQuestion(QuestionType.Dropdown)
	const [question] = await form.getQuestions()
	await question.fillTitle('Which pet?')
	await question.addAnswer('Cat')
	await question.addAnswer('Dog')

	const downloading = page.waitForEvent('download')
	await appNavigation.clickFormAction('Über pets', 'Export form')
	const download = await downloading

	expect(download.suggestedFilename()).toBe('Über pets.form.json')
	const content = await readFile(await download.path(), 'utf8')
	const file = JSON.parse(content)
	expect(file.formatVersion).toBe('1.0')
	expect(file.form.questions).toHaveLength(1)
	expect(file.form.questions[0]).toMatchObject({
		type: 'dropdown',
		text: 'Which pet?',
		options: [{ text: 'Cat' }, { text: 'Dog' }],
	})
	for (const key of ['id', 'hash', 'ownerId', 'shares', 'access', 'labels']) {
		expect(file.form).not.toHaveProperty(key)
	}

	await chooseFile(page, content)

	await expect(appNavigation.getOwnForm('Über pets (2)')).toBeVisible()
	await expect(form.titleField).toHaveValue('Über pets (2)')
	await expect(
		page.getByRole('textbox', { name: 'Title of question number 1' }),
	).toHaveValue('Which pet?')
	await expect(
		page.getByRole('textbox', { name: 'The text of option 2' }),
	).toHaveValue('Dog')
})

test('Export offers the optional parts with content', async ({
	page,
	appNavigation,
}) => {
	await chooseFile(
		page,
		formFile({
			title: 'Dinner; RSVP',
			labels: ['Animals'],
			expires: 1893456000,
		}),
	)
	const importDialog = page.getByRole('dialog', { name: 'Import form' })
	for (const part of ['Opening date', 'Labels']) {
		await importDialog
			.getByRole('checkbox', { name: part })
			.check({ force: true })
	}
	await importDialog.getByRole('button', { name: 'Import' }).click()
	await expect(importDialog).toBeHidden()

	await appNavigation.clickFormAction('Dinner; RSVP', 'Export form')
	const dialog = page.getByRole('dialog', { name: 'Export form' })
	await expect(
		dialog.getByRole('group', { name: 'Choose what else to include' }),
	).toBeVisible()
	await expect(dialog.getByRole('checkbox')).toHaveCount(2)
	await dialog.getByRole('checkbox', { name: 'Labels' }).check({ force: true })
	const downloading = page.waitForEvent('download')
	await dialog.getByRole('button', { name: 'Export' }).click()
	const download = await downloading

	expect(download.suggestedFilename()).toBe('Dinner; RSVP.form.json')
	const file = JSON.parse(await readFile(await download.path(), 'utf8'))
	expect(file.form).toMatchObject({ labels: ['Animals'] })
	expect(file.form).not.toHaveProperty('expires')
	expect(file.form).not.toHaveProperty('confirmationEmailEnabled')
})

test('Import offers the optional parts of the file', async ({
	page,
	appNavigation,
}) => {
	await chooseFile(page, formFile({ labels: ['Animals'], expires: 1893456000 }))

	const dialog = page.getByRole('dialog', { name: 'Import form' })
	await expect(dialog.getByRole('checkbox')).toHaveCount(2)
	await expect(dialog.getByRole('checkbox', { name: 'Labels' })).not.toBeChecked()
	await dialog.getByRole('checkbox', { name: 'Labels' }).check({ force: true })
	await dialog.getByRole('button', { name: 'Import' }).click()

	await expect(appNavigation.getLabelForm('Animals', 'Pets')).toBeVisible()
})

test('Import shows a confirmation email that is not allowed', async ({
	page,
	appNavigation,
}) => {
	const file = formFile({
		confirmationEmailEnabled: true,
		confirmationEmailSubject: 'Thanks',
		labels: ['Animals'],
	})
	const dialog = page.getByRole('dialog', { name: 'Import form' })
	const email = dialog.getByRole('checkbox', { name: 'Confirmation email' })

	await chooseFile(page, file)
	await expect(email).toBeDisabled()
	await expect(email).toHaveAccessibleDescription('Not allowed on this server')
	await expect(dialog.getByRole('checkbox', { name: 'Labels' })).toBeEnabled()
	await dialog.getByRole('button', { name: 'Import' }).click()
	await expect(appNavigation.getOwnForm('Pets')).toBeVisible()
	await expect(
		page.getByRole('dialog', { name: 'Form created with changes' }),
	).toBeHidden()

	const setting = ['forms', 'allowConfirmationEmail']
	await runOcc(['config:app:set', ...setting, '--value=true', '--type=boolean'])
	try {
		await expect(async () => {
			await page.reload()
			await chooseFile(page, file)
			await expect(email).toBeEnabled({ timeout: 1000 })
		}).toPass()
		await expect(email).toHaveAccessibleDescription('')
	} finally {
		await runOcc(['config:app:delete', ...setting])
	}
})

test('Import does not offer optional parts without content', async ({
	page,
	appNavigation,
}) => {
	const emptyParts = {
		confirmationEmailEnabled: false,
		confirmationEmailSubject: null,
		confirmationEmailBody: null,
		confirmationEmailQuestion: null,
		opens: 0,
		expires: 0,
		access: { permitAllUsers: false, showToAllUsers: false },
		labels: [],
	}
	await chooseFile(page, formFile(emptyParts))
	await expect(appNavigation.getOwnForm('Pets')).toBeVisible()

	await chooseFile(
		page,
		formFile({
			...emptyParts,
			access: { permitAllUsers: true, showToAllUsers: false },
		}),
	)
	const dialog = page.getByRole('dialog', { name: 'Import form' })
	await expect(dialog.getByRole('checkbox')).toHaveCount(1)
	await expect(
		dialog.getByRole('checkbox', { name: 'Opening date' }),
	).toBeVisible()
})

test('Import shows its progress until the form opens or the import fails', async ({
	page,
	appNavigation,
}) => {
	const progress = page.getByText('Importing form …')
	const importButton = page.getByRole('button', { name: 'Import form' })

	const fail = await holdImport(page, true)
	await chooseFile(page, formFile())
	await expect(progress).toBeVisible()
	await expect(importButton).toBeDisabled()
	fail()
	await expect(page.getByText('Unable to import form')).toBeVisible()
	await expect(progress).toBeHidden()
	await expect(importButton).toBeEnabled()

	const succeed = await holdImport(page, false)
	await chooseFile(page, formFile())
	await expect(progress).toBeVisible()
	succeed()
	await expect(appNavigation.getOwnForm('Pets')).toBeVisible()
	await expect(progress).toBeHidden()
	await expect(page).toHaveURL(/\/edit$/)
})

test('A failed import keeps the open form without loading it again', async ({
	page,
	appNavigation,
	form,
}) => {
	await chooseFile(page, formFile())
	await expect(appNavigation.getOwnForm('Pets')).toBeVisible()
	const question = page.getByRole('textbox', {
		name: 'Title of question number 1',
	})
	await expect(question).toHaveValue('Which pets?')

	const fail = await holdImport(page, true)
	const loaded: string[] = []
	page.on('request', (request) => {
		if (/\/api\/v3\/forms\/\d+$/.test(request.url())) {
			loaded.push(request.url())
		}
	})

	await chooseFile(page, formFile())
	await expect(page.getByText('Importing form …')).toBeVisible()
	await expect(form.titleField).toBeHidden()
	await expect(question).toBeHidden()
	fail()
	await expect(form.titleField).toHaveValue('Pets')
	await expect(question).toHaveValue('Which pets?')
	expect(loaded).toEqual([])
})

test('Loading stays in the page until the questions are rendered', async ({
	page,
	form,
}) => {
	await page.evaluate(() => {
		const changes: string[] = []
		Object.assign(window, { changes })
		const has = (nodes: NodeList, selector: string) =>
			[...nodes].some(
				(node) =>
					node instanceof Element
					&& (node.matches(selector) || node.querySelector(selector)),
			)
		new MutationObserver((records) => {
			for (const { addedNodes, removedNodes } of records) {
				if (has(removedNodes, '.forms-importing')) {
					changes.push('import removed')
				}
				if (has(addedNodes, '.form-loading')) {
					changes.push('loading added')
				}
				if (has(addedNodes, '.question')) {
					changes.push('questions added')
				}
				if (has(removedNodes, '.form-loading')) {
					changes.push('loading removed')
				}
			}
		}).observe(document.body, { childList: true, subtree: true })
	})
	await chooseFile(page, formFile())
	await expect(form.titleField).toHaveValue('Pets')
	expect(await page.evaluate(() => Reflect.get(window, 'changes'))).toEqual([
		'loading added',
		'import removed',
		'questions added',
		'loading removed',
	])
})

test('Loading a large form says that it takes long', async ({ page, form }) => {
	let release = () => {}
	const released = new Promise<void>((resolve) => {
		release = resolve
	})
	await page.route(/\/api\/v3\/forms\/\d+$/, async (route) => {
		await released
		await route.continue()
	})
	const questions = Array.from({ length: 200 }, (_, index) => ({
		type: 'short',
		text: `Question ${index + 1}`,
	}))
	await chooseFile(page, formFile({ questions }))
	await expect(
		page.getByText(
			'This form has 200 questions. Opening it may take some time.',
		),
	).toBeVisible()
	release()
	await expect(form.titleField).toHaveValue('Pets')
})

test('Cancelling the import creates no form', async ({ page, appNavigation }) => {
	await chooseFile(page, formFile({ labels: ['Animals'] }))

	const dialog = page.getByRole('dialog', { name: 'Import form' })
	await dialog.getByRole('button', { name: 'Cancel' }).click()

	await expect(dialog).toBeHidden()
	await expect(appNavigation.ownFormsLocator).toHaveCount(0)
})

test('Import names the settings that were left out', async ({
	page,
	appNavigation,
}) => {
	await chooseFile(page, formFile({ allowComments: true, theme: 'dark' }, '1.9'))

	const notice = page.getByRole('dialog', { name: 'Form created with changes' })
	await expect(notice.getByRole('list')).toHaveCount(2)
	await expect(
		notice
			.getByRole('list', {
				name: 'Not available or not allowed on this server',
			})
			.getByRole('listitem'),
	).toHaveText(['Comments'])
	await expect(
		notice
			.getByRole('list', {
				name: 'Unknown settings of a newer version of Forms',
			})
			.getByRole('listitem'),
	).toHaveText(['form.theme'])
	await notice.getByRole('button', { name: 'Close' }).last().click()
	await expect(appNavigation.getOwnForm('Pets')).toBeVisible()
})

for (const [name, content, message] of [
	['other JSON', { name: 'pets' }, 'This is not a form file.'],
	['no JSON', 'pets', 'This is not a form file.'],
	[
		'an invalid form',
		formFile({ questions: [{ type: 'mood', text: 'How?' }] }),
		'The form file is invalid at "form.questions[0].type"',
	],
] as const) {
	test(`Import refuses ${name}`, async ({ page, appNavigation }) => {
		await chooseFile(page, content)

		await expect(page.getByText(message).first()).toBeVisible()
		await expect(appNavigation.ownFormsLocator).toHaveCount(0)
	})
}

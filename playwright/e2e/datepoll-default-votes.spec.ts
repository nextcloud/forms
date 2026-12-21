/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as topBarTest } from '../support/fixtures/topBar.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest, topBarTest)

/**
 * Wait for the next saved change of the question's extra settings
 *
 * @param page the page with the editor
 * @param includes text the saved request has to contain
 */
function extraSettingsSaved(page: Page, includes: string): Promise<unknown> {
	return page.waitForRequest(
		(request) =>
			request.method() === 'PATCH'
			&& (request.postData() ?? '').includes(includes),
	)
}

/**
 * Add a slot with a default vote chosen before it is saved
 *
 * @param question the date poll question
 * @param value the datetime-local value of the slot
 * @param vote the label of the default vote, or null for none
 */
async function addSlot(
	question: Locator,
	value: string,
	vote: string | null,
): Promise<void> {
	const page = question.page()
	const newSlot = question.getByRole('listitem').last()
	if (vote !== null) {
		await newSlot.getByLabel('Default vote').selectOption({ label: vote })
	}
	const created = page.waitForResponse(
		(response) =>
			response.request().method() === 'POST'
			&& response.url().includes('/options'),
	)
	const field = newSlot.getByLabel('Add a date and time')
	await field.fill(value)
	await field.press('Enter')
	await created
}

test('Date poll slots offer their default vote to the respondent', async ({
	page,
	appNavigation,
	form,
	topBar,
}) => {
	await page.goto('apps/forms')
	await appNavigation.clickNewForm()
	await form.fillTitle('Default vote form')
	await form.addQuestion(QuestionType.DatePoll)
	const [created] = await form.getQuestions()
	await created!.fillTitle('When can you meet?')
	const question = created!.section

	// The default chosen for a new slot is stored once the slot is saved
	const yesSaved = extraSettingsSaved(page, '"defaultValue":{')
	await addSlot(question, '2027-01-18T10:00', 'Yes')
	await yesSaved
	await addSlot(question, '2027-01-19T10:00', null)
	await expect(question.getByLabel('Option 1')).toHaveValue('2027-01-18T10:00')
	await expect(question.getByLabel('Default vote').first()).toHaveValue('yes')

	const noSaved = extraSettingsSaved(page, '"no"')
	await question.getByLabel('Default vote').nth(1).selectOption({ label: 'No' })
	await noSaved

	await topBar.toggleView(FormsView.View)
	const main = page.getByRole('main')
	const slots = main.getByRole('radiogroup')
	await expect(slots.nth(0).getByRole('radio', { name: 'Yes' })).toBeChecked()
	await expect(slots.nth(1).getByRole('radio', { name: 'No' })).toBeChecked()

	// A per-slot limit removes the default "yes" and no longer offers it
	await topBar.toggleView(FormsView.Edit)
	const [editor] = await form.getQuestions()
	await editor!.openActionsMenu()
	const limitSaved = extraSettingsSaved(page, '"yesLimitPerSlot":1')
	await page
		.getByRole('checkbox', { name: 'Limit "yes" votes per option' })
		.click({ force: true })
	await limitSaved
	await page.keyboard.press('Escape')

	const defaults = editor!.section.getByLabel('Default vote')
	await expect(defaults.first()).toHaveValue('')
	await expect(defaults.nth(1)).toHaveValue('no')
	await expect(defaults.first().getByRole('option', { name: 'Yes' })).toHaveCount(
		0,
	)
})

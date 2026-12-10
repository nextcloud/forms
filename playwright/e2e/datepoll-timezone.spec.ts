/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Browser, Page } from '@playwright/test'

import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { expect, test } from '@playwright/test'
import { AppNavigationSection } from '../support/sections/AppNavigationSection.ts'
import { FormSection } from '../support/sections/FormSection.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'
import { FormsView, TopBarSection } from '../support/sections/TopBarSection.ts'

type User = Awaited<ReturnType<typeof createRandomUser>>

/**
 * Open a page of the user in a browser set to a timezone
 *
 * @param browser the browser
 * @param baseURL the Nextcloud URL
 * @param user the user to log in
 * @param timezoneId the timezone of the browser
 */
async function openIn(
	browser: Browser,
	baseURL: string | undefined,
	user: User,
	timezoneId: string,
): Promise<Page> {
	const page = await browser.newPage({
		storageState: undefined,
		baseURL,
		timezoneId,
	})
	await login(page.request, user)
	return page
}

/**
 * Add a slot to the first date poll and wait until it is saved
 *
 * @param page the page with the editor
 * @param value the datetime-local value of the slot
 */
async function addSlot(page: Page, value: string): Promise<void> {
	const [question] = await new FormSection(page).getQuestions()
	const created = page.waitForResponse(
		(response) =>
			response.request().method() === 'POST'
			&& response.url().includes('/options'),
	)
	const field = question!.section.getByLabel('Add a date and time')
	await field.fill(value)
	await field.press('Enter')
	await created
}

test('Date poll slots keep their hours when edited from another timezone', async ({
	browser,
	baseURL,
}) => {
	const user = await createRandomUser()

	const berlin = await openIn(browser, baseURL, user, 'Europe/Berlin')
	await berlin.goto('apps/forms')
	await new AppNavigationSection(berlin).clickNewForm()
	const form = new FormSection(berlin)
	await form.fillTitle('Timezone test form')
	await form.addQuestion(QuestionType.DatePoll)
	const [created] = await form.getQuestions()
	// The form view hides a question until it has a title.
	await created!.fillTitle('When can you meet?')
	const timeZoneSaved = berlin.waitForRequest(
		(request) =>
			request.method() === 'PATCH'
			&& (request.postData() ?? '').includes('"timeZone":"Europe/Berlin"'),
	)
	await addSlot(berlin, '2027-01-18T10:00')
	await timeZoneSaved
	const editUrl = berlin.url()
	await berlin.close()

	const newYork = await openIn(browser, baseURL, user, 'America/New_York')
	await newYork.goto(editUrl)
	await expect(
		newYork.getByRole('listitem', { name: /Question number \d+/i }),
	).toBeVisible()
	const [question] = await new FormSection(newYork).getQuestions()
	await expect(
		question!.section.getByRole('button', {
			name: /^Timezone of the poll: Europe\/Berlin \(UTC\+1\)/,
		}),
	).toBeVisible()
	await expect(question!.section.getByLabel('Option 1')).toHaveValue(
		'2027-01-18T10:00',
	)

	await addSlot(newYork, '2027-03-20T10:00')

	await new TopBarSection(newYork).toggleView(FormsView.View)
	const main = newYork.getByRole('main')
	// Chromium puts a narrow space before AM, so a normal space would not match.
	await expect(main.getByText(/Jan 18, 2027, 4:00\sAM/)).toBeVisible()
	await expect(main.getByText(/Mar 20, 2027, 5:00\sAM/)).toBeVisible()
	await expect(
		main.getByRole('button', {
			name: /^Timezone: America\/New_York\. /,
		}),
	).toBeVisible()
	await newYork.close()
})

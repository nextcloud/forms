/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createRandomUser } from '@nextcloud/e2e-test-server/playwright'
import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { api, waitForApiResponse } from '../support/helpers.ts'
import { QuestionType } from '../support/sections/QuestionType.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest)

test.describe('Form sharing', () => {
	test.beforeEach(async ({ page, appNavigation, form }) => {
		await page.goto('apps/forms')
		await page.waitForURL(/apps\/forms\/?$/)
		await appNavigation.clickNewForm()
		await form.fillTitle('Sharing test form')

		await form.addQuestion(QuestionType.ShortAnswer)
		const questions = await form.getQuestions()
		await questions[0].fillTitle('Test question')

		// Open the sidebar via the Share button in the TopBar
		await page.getByRole('button', { name: /Share/ }).click()
		// Sidebar opens on the Sharing tab by default — wait for it
		await expect(
			page.getByRole('complementary').getByText('Share link'),
		).toBeVisible()
	})

	test('Add a public share link', async ({ page }) => {
		// New forms start without a public link share.
		// NcActions with a single child renders it as an inline button.
		const shareLinkRow = page.locator('.share-div--link')
		const addLinkButton = shareLinkRow.getByRole('button', {
			name: /Add link/,
		})
		await expect(addLinkButton).toBeVisible()

		const linkCreated = waitForApiResponse(page, 'POST')
		await addLinkButton.click()
		await linkCreated

		// After adding, the share link entry renders NcActions with :inline="1",
		// so the first action ("Copy to clipboard") appears as an inline button.
		await expect(
			shareLinkRow.getByRole('link', { name: /Copy to clipboard/ }),
		).toBeVisible()
	})

	test('Remove a public share link', async ({ page }) => {
		// First, add a link
		const shareLinkRow = page.locator('.share-div--link')

		const linkCreated = waitForApiResponse(page, 'POST')
		await shareLinkRow.getByRole('button', { name: /Add link/ }).click()
		await linkCreated

		// The inline "Copy to clipboard" action should now be visible
		await expect(
			shareLinkRow.getByRole('link', { name: /Copy to clipboard/ }),
		).toBeVisible()

		// Open the overflow menu (the "Actions" toggle) to find "Remove link".
		// NcActions :inline="1" renders the first action inline and puts the
		// rest behind an overflow toggle button.
		await shareLinkRow.getByRole('button', { name: /Actions/ }).click()

		const linkDeleted = waitForApiResponse(page, 'DELETE')
		await page.getByRole('menuitem', { name: /Remove link/ }).click()
		await linkDeleted

		// After removal, the share link row reverts to the "no link" state.
		// NcActions collapses a single action to an inline button.
		await expect(
			shareLinkRow.getByRole('button', { name: /Add link/ }),
		).toBeVisible()
	})
})

test('Removing "View responses" also removes "Delete responses"', async ({
	page,
}) => {
	const recipient = await createRandomUser()
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 0,
		shareWith: recipient.userId,
		permissions: ['submit', 'results', 'results_delete'],
	})
	await page.goto(`apps/forms/${form.hash}/edit`)
	await page.getByRole('button', { name: 'Share', exact: true }).click()

	await page
		.getByRole('complementary')
		.getByRole('listitem')
		.filter({ hasText: recipient.userId })
		.getByRole('button')
		.first()
		.click()
	const shareUpdated = waitForApiResponse(page, 'PATCH')
	await page.getByRole('menuitemcheckbox', { name: 'View responses' }).click()
	expect((await shareUpdated).ok()).toBeTruthy()

	await expect(
		page.getByRole('menuitemcheckbox', { name: 'View responses' }),
	).not.toBeChecked()
	const { shares } = await api(page.request, 'GET', `/forms/${form.id}`)
	expect(shares).toMatchObject([{ permissions: ['submit'] }])
})

test('Permissions changed in quick succession are all saved', async ({ page }) => {
	const recipient = await createRandomUser()
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 0,
		shareWith: recipient.userId,
		permissions: ['submit'],
	})
	const savedPermissions = async () =>
		(await api(page.request, 'GET', `/forms/${form.id}`)).shares[0].permissions
	await page.goto(`apps/forms/${form.hash}/edit`)
	await page.getByRole('button', { name: 'Share', exact: true }).click()
	await page
		.getByRole('complementary')
		.getByRole('listitem')
		.filter({ hasText: recipient.userId })
		.getByRole('button')
		.first()
		.click()

	const viewResponses = page.getByRole('menuitemcheckbox', {
		name: 'View responses',
	})
	await page.getByRole('menuitemcheckbox', { name: 'Edit form' }).click()
	await viewResponses.click()
	await expect.poll(savedPermissions).toEqual(['submit', 'edit', 'results'])
	await expect(viewResponses).toBeChecked()

	await viewResponses.click()
	await expect.poll(savedPermissions).toEqual(['submit', 'edit'])
	await expect(viewResponses).not.toBeChecked()
})

test('Remove a share while its permission changes are being saved', async ({
	page,
}) => {
	const recipient = await createRandomUser()
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 0,
		shareWith: recipient.userId,
		permissions: ['submit'],
	})
	const requests: string[] = []
	let letRequestsPass = () => {}
	const allClicked = new Promise<void>((resolve) => {
		letRequestsPass = resolve
	})
	await page.route(/\/shares\/\d+$/, async (route) => {
		requests.push(route.request().method())
		await allClicked
		await route.continue()
	})
	await page.goto(`apps/forms/${form.hash}/edit`)
	await page.getByRole('button', { name: 'Share', exact: true }).click()
	const share = page
		.getByRole('complementary')
		.getByRole('listitem')
		.filter({ hasText: recipient.userId })
	await share.getByRole('button').first().click()
	const viewResponses = page.getByRole('menuitemcheckbox', {
		name: 'View responses',
	})
	await page.getByRole('menuitemcheckbox', { name: 'Edit form' }).click()
	await viewResponses.click()
	await viewResponses.click()
	await viewResponses.click()

	const shareRemoved = waitForApiResponse(page, 'DELETE')
	await page.getByRole('menuitem', { name: 'Delete' }).click()
	letRequestsPass()
	expect((await shareRemoved).ok()).toBeTruthy()

	await expect(share).toHaveCount(0)
	expect(requests).toEqual(['PATCH', 'PATCH', 'DELETE'])
	await expect(
		page.getByText('There was an error while updating the share'),
	).toHaveCount(0)
})

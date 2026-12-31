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

test('Show and change what an account can do', async ({ page }) => {
	const recipient = await createRandomUser()
	const form = await api(page.request, 'POST', '/forms')
	await api(page.request, 'POST', `/forms/${form.id}/shares`, {
		shareType: 0,
		shareWith: recipient.userId,
		permissions: ['submit', 'results'],
	})
	await page.goto(`apps/forms/${form.hash}/edit`)
	await page.getByRole('button', { name: 'Share', exact: true }).click()

	const share = page
		.getByRole('group', { name: 'Internal shares' })
		.getByRole('listitem')
		.filter({ hasText: recipient.userId })
	await share
		.getByRole('button', { name: `${recipient.userId} Can view responses` })
		.click()
	const shareUpdated = waitForApiResponse(page, 'PATCH')
	await page.getByRole('menuitemcheckbox', { name: 'Edit form' }).click()
	await shareUpdated

	await expect(
		share.getByText('Can edit the form and view responses'),
	).toBeVisible()
})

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
		await expect(page.getByRole('group', { name: 'Public links' })).toBeVisible()
	})

	test('Add public share links', async ({ page }) => {
		const publicLinks = page.getByRole('group', { name: 'Public links' })
		const createButton = publicLinks.getByRole('button', {
			name: 'Create public link',
		})

		let linkCreated = waitForApiResponse(page, 'POST')
		await createButton.click()
		await linkCreated
		await expect(publicLinks.getByRole('listitem')).toHaveText(
			/Share link(?! \()/,
		)
		await expect(
			publicLinks.getByRole('link', { name: 'Copy to clipboard' }),
		).toBeVisible()

		linkCreated = waitForApiResponse(page, 'POST')
		await createButton.click()
		await linkCreated
		await expect(publicLinks.getByRole('listitem')).toHaveText([
			/Share link \(1\)/,
			/Share link \(2\)/,
		])
	})

	test('A link that cannot be copied is shown', async ({ page }) => {
		await page.evaluate(() => {
			navigator.clipboard.writeText = () => Promise.reject(new Error('denied'))
		})
		const publicLinks = page.getByRole('group', { name: 'Public links' })
		const linkCreated = waitForApiResponse(page, 'POST')
		await publicLinks.getByRole('button', { name: 'Create public link' }).click()
		await linkCreated

		await publicLinks.getByRole('link', { name: 'Copy to clipboard' }).click()
		const dialog = page.getByRole('dialog', { name: /copy the link manually/ })
		const link = dialog.getByRole('textbox', { name: 'Link' })
		await expect(link).toHaveValue(/\/apps\/forms\/s\/\w+$/)
		await expect(link).toBeFocused()
		expect(await page.evaluate(() => getSelection()?.toString())).toBe(
			await link.inputValue(),
		)
		await dialog.getByRole('button', { name: 'Close' }).last().click()
		await expect(dialog).toBeHidden()
	})

	test('Remove a public share link', async ({ page }) => {
		const publicLinks = page.getByRole('group', { name: 'Public links' })
		const linkCreated = waitForApiResponse(page, 'POST')
		await publicLinks.getByRole('button', { name: 'Create public link' }).click()
		await linkCreated

		const link = publicLinks.getByRole('listitem')
		await link.getByRole('button', { name: 'Actions' }).click()
		const linkDeleted = waitForApiResponse(page, 'DELETE')
		await page.getByRole('menuitem', { name: 'Remove link' }).click()
		await linkDeleted

		await expect(link).toHaveCount(0)
		await expect(
			publicLinks.getByRole('button', { name: 'Create public link' }),
		).toBeVisible()
	})

	test('Show what a public share link gives access to', async ({ page }) => {
		const publicLinks = page.getByRole('group', { name: 'Public links' })
		const linkCreated = waitForApiResponse(page, 'POST')
		await publicLinks.getByRole('button', { name: 'Create public link' }).click()
		await linkCreated

		await publicLinks.getByRole('button', { name: 'Can respond' }).click()
		const linkUpdated = waitForApiResponse(page, 'PATCH')
		await page.getByRole('menuitemcheckbox', { name: 'Show summary' }).click()
		await linkUpdated

		await expect(
			publicLinks.getByText('Can respond and view the summary'),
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
	await page.keyboard.press('Escape')

	const shareRemoved = waitForApiResponse(page, 'DELETE')
	await share.getByRole('button', { name: 'Actions' }).click()
	await page.getByRole('menuitem', { name: 'Delete' }).click()
	letRequestsPass()
	expect((await shareRemoved).ok()).toBeTruthy()

	await expect(share).toHaveCount(0)
	expect(requests).toEqual(['PATCH', 'PATCH', 'DELETE'])
	await expect(
		page.getByText('There was an error while updating the share'),
	).toHaveCount(0)
})

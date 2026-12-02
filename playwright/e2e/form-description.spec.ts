/**
 * SPDX-FileCopyrightText: 2024 Ferdinand Thiessen <opensource@fthiessen.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, mergeTests } from '@playwright/test'
import { test as formTest } from '../support/fixtures/form.ts'
import { test as appNavigationTest } from '../support/fixtures/navigation.ts'
import { test as randomUserTest } from '../support/fixtures/random-user.ts'
import { test as topBarTest } from '../support/fixtures/topBar.ts'
import { FormsView } from '../support/sections/TopBarSection.ts'

const test = mergeTests(randomUserTest, appNavigationTest, formTest, topBarTest)

test.beforeEach(async ({ page }) => {
	await page.goto('apps/forms', { waitUntil: 'networkidle' })
	await page.waitForURL(/apps\/forms\/$/)
})

test.describe('Form description', () => {
	test('Can edit the description', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.fillDescription('Hello this is an example')

		await topBar.toggleView(FormsView.View)

		await expect(page.locator('.form-desc')).toContainText(
			'Hello this is an example',
		)
	})

	test('Can use Markdown in the description', async ({
		appNavigation,
		form,
		topBar,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')

		await form.fillDescription('Hello **this** is an example')

		await topBar.toggleView(FormsView.View)

		await expect(page.locator('.form-desc')).toContainText(
			'Hello this is an example',
		)
		await expect(page.locator('.form-desc').locator('strong')).toContainText(
			'this',
		)
	})

	test('Shows the rendered description once the field is left', async ({
		appNavigation,
		form,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')
		await form.fillDescription('Hello **this** is an example')
		await expect(form.descriptionField).toHaveValue(
			'Hello **this** is an example',
		)

		await form.titleField.focus()

		const preview = page.locator('.form-desc--preview')
		await expect(page.locator('textarea#form-desc')).toHaveCount(0)
		await expect(form.descriptionField).toHaveText(/Hello this is/)
		await expect(preview.locator('strong')).toHaveText('this')

		await preview.click()
		await expect(form.descriptionField).toBeFocused()
		await expect(form.descriptionField).toHaveValue(
			'Hello **this** is an example',
		)
	})

	test('Opens the description field when tabbing to the preview', async ({
		appNavigation,
		form,
		page,
	}) => {
		await appNavigation.clickNewForm()
		await form.fillTitle('Test form')
		await form.fillDescription('Some *context*')

		await form.titleField.focus()
		await expect(page.locator('.form-desc--preview')).toBeVisible()

		await page.keyboard.press('Tab')
		await expect(form.descriptionField).toBeFocused()
	})

	test(
		'Markdown links are opened in a new tab',
		{
			annotation: {
				type: 'issue',
				description: 'https://github.com/nextcloud/forms/issues/1680',
			},
		},
		async ({ appNavigation, form, topBar, page }) => {
			await appNavigation.clickNewForm()
			await form.fillTitle('Test form')

			await form.fillDescription('The link: [link-name](http://example.com)')

			await topBar.toggleView(FormsView.View)

			await expect(page.locator('.form-desc')).toContainText(
				'The link: link-name',
			)
			const link = page.locator('.form-desc').getByRole('link')

			await expect(link).toContainText('link-name')
			await expect(link).toHaveAttribute('href', 'http://example.com')
			await expect(link).toHaveAttribute('target', '_blank')

			// check opening works
			// lets mock the response to not need to query that server for real
			page.context().route(/example\.com/, (route) =>
				route.fulfill({
					body: '<!doctype html><meta charset=utf-8><title>success</title>',
					status: 200,
					contentType: 'text/html; charset=utf-8',
				}),
			)
			const pagePromise = page.context().waitForEvent('page', {})
			await link.click()
			const newPage = await pagePromise
			await expect(newPage).toHaveTitle('success')
		},
	)
})

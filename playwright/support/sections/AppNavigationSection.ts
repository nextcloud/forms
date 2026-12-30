/*!
 * SPDX-FileCopyrightText: 2024 Ferdinand Thiessen <opensource@fthiessen.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

export class AppNavigationSection {
	public readonly navigationLocator: Locator
	public readonly newFormLocator: Locator
	public readonly filterLocator: Locator
	public readonly favoriteFormsLocator: Locator
	public readonly ownFormsLocator: Locator
	public readonly sharedFormsLocator: Locator

	constructor(public readonly page: Page) {
		this.navigationLocator = this.page.getByRole('navigation', {
			name: 'Forms navigation',
		})
		this.newFormLocator = this.navigationLocator.getByRole('button', {
			name: 'New form',
		})
		this.filterLocator = this.navigationLocator.getByRole('searchbox', {
			name: 'Filter forms',
		})
		this.favoriteFormsLocator = this.navigationLocator
			.getByRole('list', { name: 'Favorites' })
			.getByRole('listitem')
		this.ownFormsLocator = this.navigationLocator
			.getByRole('list', { name: 'Your forms' })
			.getByRole('listitem')
		this.sharedFormsLocator = this.navigationLocator
			.getByRole('list', { name: 'Shared with you' })
			.getByRole('listitem')
	}

	public async clickNewForm(): Promise<void> {
		await this.newFormLocator.click()
		await this.page.waitForURL(/apps\/forms\/.+/)
	}

	public async openArchivedForms(): Promise<void> {
		await this.navigationLocator
			.getByRole('link', { name: 'Archived forms' })
			.click()
		await this.page.waitForURL(/apps\/forms\/archived$/)
	}

	public async openLabels(): Promise<void> {
		await this.navigationLocator
			.getByRole('link', { name: 'Labels', exact: true })
			.click()
		await this.page.waitForURL(/apps\/forms\/labels$/)
	}

	public getOwnForm(name: string | RegExp): Locator {
		return this.ownFormsLocator.getByRole('link', { name })
	}

	public async toggleSection(name: string): Promise<void> {
		await this.navigationLocator
			.getByRole('button', { name, exact: true })
			.click()
	}

	public getFavoriteForm(name: string | RegExp): Locator {
		return this.favoriteFormsLocator.getByRole('link', { name })
	}

	public getLabelForms(label: string): Locator {
		return this.navigationLocator
			.getByRole('list', { name: label, exact: true })
			.getByRole('listitem')
			.filter({ has: this.page.getByRole('link') })
	}

	public getLabelForm(label: string, name: string | RegExp): Locator {
		return this.getLabelForms(label).getByRole('link', { name })
	}

	public async openFormLabels(form: string | RegExp): Promise<void> {
		await this.clickFormAction(form, 'Labels')
	}

	public async clickLabelAction(
		label: string,
		action: string | RegExp,
	): Promise<void> {
		await this.clickActionOf(`Actions for label ${label}`, action)
	}

	public async clickSectionAction(
		section: string,
		action: string | RegExp,
	): Promise<void> {
		await this.clickActionOf(`Actions for section ${section}`, action)
	}

	private async clickActionOf(
		menu: string,
		action: string | RegExp,
	): Promise<void> {
		await this.navigationLocator.getByRole('button', { name: menu }).click()
		const opened = this.page
			.getByRole('dialog', { name: menu })
			.or(this.page.getByRole('menu', { name: menu }))
		await opened
			.getByRole('button', { name: action })
			.or(opened.getByRole('menuitem', { name: action }))
			.click()
	}

	public async clickFormAction(
		form: string | RegExp,
		action: string | RegExp,
	): Promise<void> {
		const item = this.navigationLocator
			.getByRole('listitem')
			.filter({ has: this.page.getByRole('link', { name: form }) })
		await item.hover()
		await item.getByRole('button', { name: 'Form actions' }).click()
		await this.page.getByRole('menuitem', { name: action }).click()
	}
}

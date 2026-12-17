/*!
 * SPDX-FileCopyrightText: 2024 Ferdinand Thiessen <opensource@fthiessen.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'
import type { GridSubtype, LinearScaleSubtype } from './QuestionType.ts'

import { expect } from '@playwright/test'
import { waitForApiResponse } from '../helpers.ts'
import { QuestionSection } from './QuestionSection.ts'
import { QuestionType } from './QuestionType.ts'

const questionCategories: Partial<Record<QuestionType, string>> = {
	[QuestionType.Checkboxes]: 'Choice',
	[QuestionType.Date]: 'Date/Time',
	[QuestionType.DatePoll]: 'Date/Time',
	[QuestionType.Dropdown]: 'Choice',
	[QuestionType.LongAnswer]: 'Text',
	[QuestionType.RadioButtons]: 'Choice',
	[QuestionType.ShortAnswer]: 'Text',
}

export class FormSection {
	public readonly mainContent: Locator
	public readonly titleField: Locator
	public readonly descriptionField: Locator
	public readonly newQuestionButton: Locator
	private readonly questionItems: Locator

	constructor(public readonly page: Page) {
		this.mainContent = this.page.getByRole('main')
		this.questionItems = this.page.getByRole('listitem', {
			name: /Question number \d+/i,
		})
		this.newQuestionButton = this.page.getByRole('button', {
			name: 'Add a question',
		})
		this.titleField = this.mainContent.getByRole('textbox', {
			name: 'Form title',
		})
		this.descriptionField = this.mainContent.getByRole('textbox', {
			name: 'Description',
			exact: true,
		})
	}

	public async fillTitle(text: string): Promise<void> {
		const update = this.getFormUpdatedPromise()
		await this.titleField.fill(text)
		await update
	}

	public async fillDescription(text: string): Promise<void> {
		const update = this.getFormUpdatedPromise()
		await this.descriptionField.fill(text)
		await update
	}

	public async addQuestion(
		type: QuestionType,
		subtype?: GridSubtype | LinearScaleSubtype,
	): Promise<void> {
		const count = await this.questionItems.count()
		const created = waitForApiResponse(this.page, 'POST')
		await this.newQuestionButton.click()
		const category = questionCategories[type]
		if (category) {
			await this.page
				.getByRole('menuitem', { name: category, exact: true })
				.click()
		}
		await this.page.getByRole('menuitem', { name: type, exact: true }).click()
		if (subtype !== undefined) {
			await this.page.getByRole('menuitem', { name: subtype }).click()
		}
		await created
		await expect(this.questionItems).toHaveCount(count + 1)
	}

	public async getQuestions(): Promise<QuestionSection[]> {
		return this.questionItems
			.all()
			.then((items) =>
				items.map((item) => new QuestionSection(this.page, item)),
			)
	}

	private getFormUpdatedPromise() {
		return waitForApiResponse(this.page, 'PATCH')
	}
}

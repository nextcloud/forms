/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page, Response } from '@playwright/test'

export class SubmitSection {
	public readonly backButton: Locator
	public readonly clearFormButton: Locator
	public readonly nextButton: Locator
	public readonly submitButton: Locator
	public readonly successMessage: Locator

	constructor(public readonly page: Page) {
		this.backButton = this.page.getByRole('button', { name: 'Back' })
		this.clearFormButton = this.page.getByRole('button', { name: 'Clear form' })
		this.nextButton = this.page.getByRole('button', { name: 'Next' })
		this.submitButton = this.page.getByRole('button', { name: 'Submit' })
		this.successMessage = this.page
			.getByRole('main')
			.locator('.forms-emptycontent')
			.getByText('Thank you for completing the form!')
	}

	/**
	 * Get a question's list item by its title text.
	 * Questions render as <li aria-label="Question number N">,
	 * and each contains a heading with the title text.
	 *
	 * @param name the title of the question
	 */
	public getQuestion(name: string | RegExp): Locator {
		return this.page
			.getByRole('listitem')
			.filter({ has: this.page.getByRole('heading', { name }) })
	}

	/**
	 * Fill a short/long text question by its title.
	 * QuestionShort renders <input aria-labelledby="qN_title">,
	 * QuestionLong renders <textarea aria-labelledby="qN_title">.
	 * Both are matched by getByRole('textbox').
	 *
	 * @param questionName the title of the question
	 * @param value the answer to the question
	 */
	public async fillText(
		questionName: string | RegExp,
		value: string,
	): Promise<void> {
		const question = this.getQuestion(questionName)
		await question.getByRole('textbox').fill(value)
	}

	/**
	 * Check a checkbox option within a question.
	 * QuestionMultiple renders NcCheckboxRadioSwitch as
	 * <input type="checkbox"> with the option text as label.
	 *
	 * @param questionName the title of the question
	 * @param optionName the name of the option to check
	 */
	public async checkOption(
		questionName: string | RegExp,
		optionName: string | RegExp,
	): Promise<void> {
		const question = this.getQuestion(questionName)
		await question
			.getByRole('checkbox', { name: optionName })
			.check({ force: true })
	}

	/**
	 * Check a radio option within a question.
	 * QuestionMultiple (unique) renders NcCheckboxRadioSwitch as
	 * <input type="radio"> with the option text as label.
	 *
	 * @param questionName the title of the question
	 * @param optionName the name of the option to check
	 */
	public async checkRadio(
		questionName: string | RegExp,
		optionName: string | RegExp,
	): Promise<void> {
		const question = this.getQuestion(questionName)
		await question
			.getByRole('radio', { name: optionName })
			.check({ force: true })
	}

	/**
	 * Get the input element of a grid question cell.
	 * QuestionGrid renders a table.answer-grid where the first column
	 * contains the row labels and each following cell one input
	 * (checkbox, radio or number input depending on the cell type).
	 *
	 * @param questionName the title of the question
	 * @param rowName the label of the grid row
	 * @param columnName the label of the grid column
	 */
	public async getGridCellInput(
		questionName: string | RegExp,
		rowName: string | RegExp,
		columnName: string | RegExp,
	): Promise<Locator> {
		const grid = this.getQuestion(questionName).locator('table.answer-grid')
		const columnIndex = await grid
			.getByRole('columnheader', { name: columnName })
			.evaluate((element) => (element as HTMLTableCellElement).cellIndex)
		return grid
			.getByRole('row', { name: rowName })
			.getByRole('cell')
			.nth(columnIndex)
			.locator('input')
	}

	/**
	 * Check a checkbox or radio cell of a grid question.
	 *
	 * @param questionName the title of the question
	 * @param rowName the label of the grid row
	 * @param columnName the label of the grid column
	 */
	public async checkGridCell(
		questionName: string | RegExp,
		rowName: string | RegExp,
		columnName: string | RegExp,
	): Promise<void> {
		const cellInput = await this.getGridCellInput(
			questionName,
			rowName,
			columnName,
		)
		await cellInput.check({ force: true })
	}

	/**
	 * Select a dropdown option.
	 * QuestionDropdown renders NcSelect which uses role="combobox".
	 *
	 * @param questionName the title of the question
	 * @param optionName the name of the option to check
	 */
	public async selectDropdown(
		questionName: string | RegExp,
		optionName: string | RegExp,
	): Promise<void> {
		const question = this.getQuestion(questionName)
		await question.getByRole('combobox').click()
		// NcSelect renders its option list in a teleported element outside the question <li>
		await this.page.getByRole('option', { name: optionName }).click()
	}

	/**
	 * Rank an option by clicking it in the unranked pool.
	 *
	 * @param questionName the title of the question
	 * @param optionName the option text to move into ranked list
	 */
	public async rankOption(
		questionName: string | RegExp,
		optionName: string | RegExp,
	): Promise<void> {
		const question = this.getQuestion(questionName)
		await question.getByRole('button', { name: optionName }).click()
	}

	/**
	 * Click clear form and confirm the dialog.
	 */
	public async clearForm(): Promise<void> {
		await this.clearFormButton.click()
		const dialog = this.page.getByRole('dialog', { name: 'Clear form' })
		await dialog.getByRole('button', { name: 'Clear' }).click()
	}

	/**
	 * Upload a file to a file question and wait for the upload to finish.
	 *
	 * @param questionName the title of the question
	 * @param fileName the name of the file
	 * @param content the content of the file
	 */
	public async uploadFile(
		questionName: string | RegExp,
		fileName: string,
		content: string,
	): Promise<void> {
		const uploaded = this.page.waitForResponse(
			(resp) =>
				resp.request().method() === 'POST'
				&& resp.request().url().includes('/submissions/files/'),
		)
		await this.getQuestion(questionName)
			.locator('input[type="file"]')
			.setInputFiles({
				name: fileName,
				mimeType: 'text/plain',
				buffer: Buffer.from(content),
			})
		await uploaded
		await this.getQuestion(questionName).getByText(fileName).waitFor()
	}

	/**
	 * Delete a file from a file question. Its delete button only shows on hover.
	 *
	 * @param questionName the title of the question
	 * @param fileName the name of the file
	 */
	public async deleteFile(
		questionName: string | RegExp,
		fileName: string,
	): Promise<void> {
		const question = this.getQuestion(questionName)
		const file = question.getByRole('listitem').filter({ hasText: fileName })
		await file.hover()
		await file.getByRole('button', { name: 'Delete' }).click()
		await question.getByText(fileName).waitFor({ state: 'detached' })
	}

	/** Click submit and wait for the API response. */
	public async submit(): Promise<Response> {
		const response = this.page.waitForResponse(
			(resp) =>
				(resp.request().method() === 'POST'
					|| resp.request().method() === 'PUT')
				&& resp.request().url().includes('/api/v3/forms/')
				&& resp.request().url().includes('/submissions'),
		)
		await this.submitButton.click()
		return response
	}
}

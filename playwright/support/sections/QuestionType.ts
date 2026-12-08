/**
 * SPDX-FileCopyrightText: 2024 Ferdinand Thiessen <opensource@fthiessen.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export enum QuestionType {
	Checkboxes = 'Checkboxes',
	Color = 'Color',
	Content = 'Content',
	Date = 'Date',
	DatePoll = 'Date poll',
	Dropdown = 'Dropdown',
	File = 'File',
	Grid = 'Grid',
	LinearScale = 'Linear scale',
	LongAnswer = 'Long text',
	Ranking = 'Ranking',
	RadioButtons = 'Radio buttons',
	ShortAnswer = 'Short answer',
}

/**
 * Cell type subtypes available for grid questions.
 * Labels of the entries in the grid subtype menu.
 */
export enum GridSubtype {
	Checkboxes = 'Checkboxes',
	Number = 'Number',
	RadioButtons = 'Radio buttons',
}

/**
 * Labels of the entries in the linear scale subtype menu.
 */
export enum LinearScaleSubtype {
	Numbers = 'Numbers',
	Rating = 'Rating',
	Promoter = 'Promoter score',
}

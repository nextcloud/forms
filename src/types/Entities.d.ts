/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export interface FormsOption {
	local?: boolean
	id: number
	correlationId: string
	text: string
	name?: string
	order?: number
	questionId: number
	optionType: string
	media?: FormsMedia | null
}

export interface FormsShare {
	id?: number
	formId?: number
	shareType: number
	permissions?: string[]
	shareWith?: string
	displayName?: string
}

export interface FormsAnswer {
	id: number
	submissionId?: number
	questionId: number
	questionName?: string
	text: string
	fileId?: number
}

export interface FormsSubmission {
	id: number
	formId?: number
	userId: string
	timestamp: number | string
	answers: FormsAnswer[]
	userDisplayName: string
}

export type DatePollVote = 'yes' | 'no' | 'maybe'

export interface DatePollCount {
	optionId: number
	text: string
	yes: number
	no: number
	maybe: number
}

export interface FormsQuestionExtraSettings {
	allowOtherAnswer?: boolean
	shuffleOptions?: boolean
	optionsLimitMax?: number
	optionsLimitMin?: number
	questionType?: string
	optionsLabelLowest?: string
	optionsLabelHighest?: string
	optionsLowest?: number
	optionsHighest?: number
	inputType?: string
	inputValidation?: string
	isRange?: boolean
	dateMinLimit?: string
	dateMaxLimit?: string
	dateMinLimitType?: string
	dateMaxLimitType?: string
	dateMinLimitTypeAmount?: number
	dateMaxLimitTypeAmount?: number
	fileFormats?: string[]
	fileMaxFiles?: number
	fileMaxSize?: number
	goTo?: FormsJump[]
	next?: FormsJumpTarget
	media?: FormsMedia | null
	[key: string]: unknown
}

/** The image above the title of a form, from the public share link `url` or the library image of file name `library` */
export interface FormsHeaderImage {
	url?: string
	library?: string
	alt?: string | null
	editable?: boolean
}

/** A form file in the Templates folder of the user */
export interface FormsTemplate {
	id: number
	name: string
	title: string
	color: string | null
	headerImage: FormsHeaderImage | null
	parts: ('confirmationMail' | 'datesAndAccess' | 'labels')[]
}

/** An image of the header image library */
export interface FormsLibraryImage {
	name: string
	title: string
	alt: string
	shipped: boolean
}

/** One image, video or audio item of a question, or the image of an option; the server sets `type` from `url` */
export interface FormsMedia {
	url?: string | null
	alt?: string | null
	type?: 'image' | 'video' | 'audio' | null
	editable?: boolean | null
}

/** A later question by correlation ID, or the end of the form as `'submit'` */
export type FormsJumpTarget = string

/** Where an answer leads: an option by correlation ID, the answer "Other", or a value of a linear scale */
export interface FormsJump {
	option?: string
	other?: true
	value?: number
	target: FormsJumpTarget
}

export interface FormsQuestion {
	id: number
	correlationId: string
	formId?: number | null
	text: string
	type: string
	order?: number | null
	options?: FormsOption[]
	answers?: FormsAnswer[]
	description?: string
	isRequired?: boolean
	name?: string
	extraSettings?: FormsQuestionExtraSettings | null
	[key: string]: unknown
}

export interface FormsAccess {
	permitAllUsers?: boolean
	showToAllUsers?: boolean
	[key: string]: unknown
}

export interface FormsLabel {
	id: number
	name: string
	type: 'custom' | 'favorites' | 'owned' | 'shared'
	collapsed: boolean
}

export interface FormsForm {
	id: number
	hash: string
	title: string
	description: string
	partial?: boolean
	favorite?: boolean
	labels?: number[]
	ownerId: string
	ownerDisplayName?: string
	shareTypes?: number[]
	created: number
	access: FormsAccess | Record<string, unknown>
	expires: number
	opens: number
	fileFormat?: string | null
	fileTechnicalKeys?: boolean
	fileId?: number | null
	filePath?: string | null
	isAnonymous: boolean
	isMaxSubmissionsReached: boolean
	lastUpdated: number
	submitMultiple: boolean
	allowEditSubmissions: boolean
	showExpiration: boolean
	canSubmit: boolean
	permissions: string[]
	questions: FormsQuestion[]
	state: 0 | 1 | 2
	lockedBy?: string | null
	lockedUntil?: number | null
	maxSubmissions?: number | null
	deletedAt?: number | null
	color?: string | null
	shares: FormsShare[]
	submissionCount?: number
	submissionMessage?: string | null
	confirmationEmailEnabled: boolean
	confirmationEmailSubject?: string | null
	confirmationEmailBody?: string | null
	confirmationEmailQuestionId?: number | null
	allowComments: boolean
	shuffleQuestions: boolean
	showProgressBar: boolean
	headerImage: FormsHeaderImage | null
	submissions?: FormsSubmission[]
}

export interface MaxStringLengths {
	questionText: number
	questionDescription: number
	optionText: number
	answerText: number
	submissionMessage: number
	formTitle: number
	formDescription: number
	optionsLabelLowest: number
	optionsLabelHighest: number
	fileFormats: number
	[key: string]: number
}

export type GridQuestionValues = Record<
	number,
	number | string | (number | string)[] | Record<number, number | string>
>

/** Statistics for a single option in a countable question (e.g., multiple choice, checkboxes) */
export interface OptionStats extends Omit<FormsOption, 'correlationId'> {
	count: number
	percentage: number
	best?: boolean
}

/** Answer totals of one question, as returned by the summary endpoint */
export interface FormsQuestionSummary {
	questionId: number
	noResponse: number
	counts?: { text: string; count: number }[]
	ranks?: { optionId: number; rankSum: number; count: number }[]
	cells?: { rowId: number; columnId: number; count: number; sum: number }[]
	votes?: {
		submissionId: number
		userId: string
		userDisplayName: string
		text: string
	}[]
	answers?: { text: string; fileId?: number; end?: string }[]
}

/** Response of the summary endpoints */
export interface FormsSummary {
	questions: FormsQuestion[]
	submissionsCount: number
	summaries: FormsQuestionSummary[]
}

/** A question or option that an update from a form file changes */
export interface FormsFormUpdateElement {
	actions: ('added' | 'removed' | 'restored' | 'changed' | 'moved')[]
	element: 'question' | 'option'
	id: number | null
	correlationId: string
	questionCorrelationId: string | null
	questionType: string
	optionType: string | null
	text: string
	hasAnswers?: boolean
	answerCount?: number
}

/** What an update from a form file changes */
export interface FormsFormUpdate {
	fingerprint: string
	needsConfirmation: boolean
	elements: FormsFormUpdateElement[]
	settings: string[]
	warnings: (
		| 'anonymousDisabled'
		| 'anonymousEnabled'
		| 'confirmationRecipientRemoved'
		| 'linkedFileColumnsRemoved'
		| 'maxSubmissionsReached'
	)[]
	removedJumps: string[]
	droppedKeys: string[]
}

/** Statistics for a single option in a ranking question (Borda count) */
export interface BordaRankStats {
	id: number | string
	text: string
	bordaTotal: number
	rankSum: number
	count: number
	avgRank: string | number
	best?: boolean
}

/** Statistics for a single cell in a grid question response matrix */
export interface GridMatrixCell {
	answersCount: number
	percentage: number
	totalValue: number
	averageValue: string | number
}

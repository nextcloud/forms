/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { InjectionKey } from 'vue'
import type {
	FormsForm,
	FormsShare,
	GridQuestionValues,
} from '../types/Entities.d.ts'

import { showWarning } from '@nextcloud/dialogs'
import { n } from '@nextcloud/l10n'
import { provide } from 'vue'

export interface ReadOnlyAnswers {
	/** The number of links with a read-only answer for a question */
	countLinks: (questionId: number) => number
	/** Warn about the links whose read-only answer has an option that was deleted */
	onOptionDeleted: (questionId: number, optionId: number) => void
}

export const READ_ONLY_ANSWERS_KEY: InjectionKey<ReadOnlyAnswers> =
	Symbol('readOnlyAnswers')

/**
 * Whether an answer has an option, or a row or column of a grid
 *
 * @param answer the answer
 * @param optionId the id of the option
 */
function hasOption(
	answer: string[] | GridQuestionValues,
	optionId: string,
): boolean {
	if (Array.isArray(answer)) {
		return answer.map(String).includes(optionId)
	}
	return Object.entries(answer).some(
		([rowId, cells]) =>
			rowId === optionId
			|| (typeof cells === 'object' && !Array.isArray(cells)
				? optionId in cells
				: [cells].flat().map(String).includes(optionId)),
	)
}

/**
 * Provide the questions of the editor with the read-only answers on the links of the form
 *
 * @param getForm the form
 * @param updateShares called with the shares of the form after some of them became invalid
 */
export function provideReadOnlyAnswers(
	getForm: () => FormsForm,
	updateShares: (shares: FormsShare[]) => void,
): void {
	const getShares = (questionId: number): FormsShare[] =>
		(getForm().shares ?? []).filter(
			(share) => share.readOnlyAnswers?.[questionId],
		)

	provide(READ_ONLY_ANSWERS_KEY, {
		countLinks: (questionId) => getShares(questionId).length,

		onOptionDeleted: (questionId, optionId) => {
			const affected = getShares(questionId).filter((share) =>
				hasOption(share.readOnlyAnswers![questionId], String(optionId)),
			)
			if (affected.length === 0) {
				return
			}
			showWarning(
				n(
					'forms',
					'%n link has a read-only answer with this option and takes no more responses. Change the answer in the sharing settings.',
					'%n links have a read-only answer with this option and take no more responses. Change the answers in the sharing settings.',
					affected.length,
				),
			)
			updateShares(
				(getForm().shares ?? []).map((share) =>
					affected.includes(share)
						? {
								...share,
								invalidReadOnlyAnswers: [
									...new Set([
										...(share.invalidReadOnlyAnswers ?? []),
										questionId,
									]),
								],
							}
						: share,
				),
			)
		},
	})
}

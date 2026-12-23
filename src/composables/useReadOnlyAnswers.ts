/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { InjectionKey } from 'vue'
import type { FormsForm, FormsShare } from '../types/Entities.d.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { showWarning } from '@nextcloud/dialogs'
import { n } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, provide } from 'vue'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

export interface ReadOnlyAnswers {
	countLinks: (questionId: number) => number
	onQuestionSaved: (questionId: number) => Promise<void>
}

export const READ_ONLY_ANSWERS_KEY: InjectionKey<ReadOnlyAnswers> =
	Symbol('readOnlyAnswers')

/**
 * Provide the questions of the editor with the read-only answers on the links of the form:
 * the number of links with one for a question, and a check after a saved change to a question,
 * which updates the links whose answer is not valid anymore and warns about new ones
 *
 * @param getForm the form
 * @param updateShares called with the shares of the form after some of them became invalid
 */
export function provideReadOnlyAnswers(
	getForm: () => FormsForm,
	updateShares: (shares: FormsShare[]) => void,
): void {
	const allShares = computed<FormsShare[]>(() => getForm().shares ?? [])
	const getShares = (questionId: number): FormsShare[] =>
		allShares.value.filter((share) => share.readOnlyAnswers?.[questionId])

	const changedQuestionIds = new Set<number>()
	let latestCheck = 0

	provide(READ_ONLY_ANSWERS_KEY, {
		countLinks: (questionId) => getShares(questionId).length,

		onQuestionSaved: async (questionId) => {
			if (getShares(questionId).length === 0) {
				return
			}
			changedQuestionIds.add(questionId)
			const check = ++latestCheck
			let invalidIds: Map<number | undefined, number[] | undefined>
			try {
				const { shares } = OcsResponse2Data<FormsForm>(
					await axios.get(
						generateOcsUrl('apps/forms/api/v3/forms/{id}', {
							id: getForm().id,
						}),
					),
				)
				invalidIds = new Map(
					shares.map((share) => [share.id, share.invalidReadOnlyAnswers]),
				)
			} catch (error) {
				logger.error('Error while checking the read-only answers', { error })
				return
			}

			if (check !== latestCheck) {
				return
			}

			const closed = allShares.value.filter((share) =>
				invalidIds
					.get(share.id)
					?.some(
						(id) =>
							changedQuestionIds.has(id)
							&& !share.invalidReadOnlyAnswers?.includes(id),
					),
			)
			changedQuestionIds.clear()
			if (closed.length > 0) {
				showWarning(
					getCurrentUser()?.uid === getForm().ownerId
						? n(
								'forms',
								'%n link takes no more responses, as its read-only answer to this question is not valid anymore. Change the answer in the sharing settings.',
								'%n links take no more responses, as their read-only answers to this question are not valid anymore. Change the answers in the sharing settings.',
								closed.length,
							)
						: n(
								'forms',
								'%n link takes no more responses, as its read-only answer to this question is not valid anymore. Only the owner of the form can change the answer.',
								'%n links take no more responses, as their read-only answers to this question are not valid anymore. Only the owner of the form can change the answers.',
								closed.length,
							),
				)
			}
			updateShares(
				allShares.value.map((share) =>
					invalidIds.has(share.id)
						? {
								...share,
								invalidReadOnlyAnswers: invalidIds.get(share.id),
							}
						: share,
				),
			)
		},
	})
}

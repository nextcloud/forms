/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Ref } from 'vue'
import type { FormsForm, FormsQuestion, FormsShare } from '../types/Entities.d.ts'
import type { AnswersMap } from '../utils/Answers.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { showError, showWarning } from '@nextcloud/dialogs'
import { emit as emitEvent } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, inject, nextTick, ref, watch } from 'vue'
import { routeLocationKey, routerKey } from 'vue-router'
import { FormState } from '../models/Constants.ts'
import { PERMISSION_TYPES } from '../models/Permissions.ts'
import { hasValues, toTextValues } from '../utils/Answers.ts'
import { getRefusal } from '../utils/getRefusal.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'
import {
	getPrefillParams,
	isHidden,
	isPrefillable,
	isPrefillableAnswer,
} from '../utils/PrefilledLink.ts'
import { useShareLink } from './useShareLink.ts'
import { useShareTypes } from './useShareTypes.ts'

interface LinkContent {
	answers: AnswersMap
	questions: FormsQuestion[]
	validAnswerIds: Set<number>
	unanswered?: FormsQuestion
}

interface PrefilledLinkOptions {
	answers: Ref<AnswersMap>
	isFormLocked: Ref<boolean>
	getForm: () => FormsForm
	getLinkContent: () => LinkContent
	toOfferedAnswers: (answers: AnswersMap) => AnswersMap
	goToPageOf: (question: FormsQuestion) => Promise<void>
	validateQuestion: (questionId: number) => Promise<unknown>
	updateForm: (form: FormsForm) => void
}

/**
 * Building a pre-filled link from the answers in the submit view: the share whose link gets the answers,
 * the answers that are read-only in it, and copying the link after saving them on the share
 *
 * @param options the answers and the form, and functions of the submit view
 */
export function usePrefilledLink(options: PrefilledLinkOptions) {
	const { answers } = options
	const route = inject(routeLocationKey, null)
	const router = inject(routerKey, null)
	const { SHARE_TYPES } = useShareTypes()
	const { copyLink, getInternalShareLink, getPublicShareLink } = useShareLink({
		PERMISSION_TYPES,
		SHARE_TYPES,
	})

	/**
	 * Whether the view builds a link with the given answers instead of submitting them
	 */
	const isPrefillMode = computed<boolean>(() => route?.name === 'prefill')

	/**
	 * The id of the share whose link gets the answers, undefined for the internal link
	 */
	const prefillShareId = computed(() => route?.query.share)
	const prefillShare = computed<FormsShare | undefined>(() =>
		(options.getForm().shares ?? []).find(
			(share) => String(share.id) === prefillShareId.value,
		),
	)

	/**
	 * Whether the user can change the read-only answers of the link that is being built: everyone who may edit the link, unless the form is locked or archived
	 */
	const canChangeReadOnly = computed<boolean>(
		() =>
			Boolean(prefillShare.value?.canEdit)
			&& !options.isFormLocked.value
			&& options.getForm().state !== FormState.FormArchived,
	)

	/**
	 * The questions whose answers will be read-only in the link being built
	 */
	const readOnlyIds = ref<Set<number>>(new Set())

	/**
	 * The questions without a valid read-only answer to show even if a jump skips them
	 */
	const idsToCorrect = ref<Set<number>>(new Set())
	const showReadOnlyDialog = ref(false)
	const isSavingReadOnly = ref(false)

	/**
	 * Whether the user can make the answer to a question read-only in the link being built
	 *
	 * @param question the question
	 */
	function canBeReadOnly(question: FormsQuestion): boolean {
		return (
			!!prefillShare.value
			&& canChangeReadOnly.value
			&& isPrefillable(question)
		)
	}

	/**
	 * Make the answer to a question read-only in the link being built, or editable
	 *
	 * @param question the question
	 * @param readOnly whether the answer is read-only
	 */
	function setReadOnly(question: FormsQuestion, readOnly: boolean): void {
		const ids = new Set(readOnlyIds.value)
		if (readOnly) {
			ids.add(question.id)
		} else {
			ids.delete(question.id)
		}
		readOnlyIds.value = ids
	}

	/**
	 * The stored read-only answers of the share whose link is being built, to questions respondents can answer
	 */
	function getStoredReadOnlyAnswers(): AnswersMap {
		const stored = prefillShare.value?.readOnlyAnswers ?? {}
		const offered = options.toOfferedAnswers(stored)
		return Object.fromEntries(
			Object.entries(stored).filter(([questionId]) => questionId in offered),
		)
	}

	/**
	 * Take over the read-only answers of the share whose link is being built
	 */
	function loadReadOnlyAnswers(): void {
		const stored = options.toOfferedAnswers(getStoredReadOnlyAnswers())
		readOnlyIds.value = new Set(Object.keys(stored).map(Number))
		idsToCorrect.value = new Set(
			canChangeReadOnly.value
				? prefillShare.value?.invalidReadOnlyAnswers
				: [],
		)
		answers.value = { ...answers.value, ...stored }
	}

	/**
	 * Make all answers in the link being built editable
	 */
	function resetReadOnlyAnswers(): void {
		readOnlyIds.value = new Set()
		idsToCorrect.value = new Set()
	}

	/**
	 * The answers that will be read-only in the link being built, also those to questions its path skips
	 */
	function getChosenReadOnlyAnswers(): AnswersMap {
		return options.toOfferedAnswers(
			Object.fromEntries(
				Object.entries(answers.value).filter(([questionId]) =>
					readOnlyIds.value.has(Number(questionId)),
				),
			),
		)
	}

	/**
	 * Whether the read-only answers of the link being built were changed and not saved yet
	 */
	const hasUnsavedReadOnly = computed<boolean>(
		() =>
			!!prefillShare.value
			&& canChangeReadOnly.value
			&& !isSavingReadOnly.value
			&& JSON.stringify(getChosenReadOnlyAnswers())
				!== JSON.stringify(
					options.toOfferedAnswers(getStoredReadOnlyAnswers()),
				),
	)

	/**
	 * The current editable answers as the fragment of a link
	 */
	function getEditableAnswers(): string {
		return getPrefillParams(
			options.getForm().questions,
			Object.fromEntries(
				Object.entries(options.getLinkContent().answers).filter(
					([questionId]) => !readOnlyIds.value.has(Number(questionId)),
				),
			),
		).toString()
	}

	/**
	 * Copy the link of a share, or the internal link without one, with answers in its fragment, and name a hidden question whose required answer is missing
	 *
	 * @param event the event that asked for the link
	 * @param fragment the answers
	 * @param unanswered the hidden question without an answer
	 * @param share the link share
	 */
	async function copyWithAnswers(
		event: Event,
		fragment: string,
		unanswered?: FormsQuestion,
		share?: FormsShare,
	): Promise<void> {
		const link = new URL(
			share
				? getPublicShareLink(share)
				: getInternalShareLink(options.getForm().hash),
		)
		link.hash = fragment
		await copyLink(event, link.href)
		if (unanswered) {
			showWarning(
				t(
					'forms',
					'The link has no answer to "{question}". People cannot open the form until you add one to the link.',
					{ question: unanswered.text },
					{ escape: false, sanitize: false },
				),
			)
		}
	}

	/**
	 * The event that opened the dialog about changed read-only answers
	 */
	let copyEvent: Event

	/**
	 * Copy the pre-filled link after saving changed read-only answers; if the link already has some, ask first whether to change it or to create a new one
	 *
	 * @param event The submit event of the form
	 */
	async function copyPrefilledLink(event: Event): Promise<void> {
		if (isSavingReadOnly.value) {
			return
		}
		const share = prefillShare.value
		if (prefillShareId.value && !share) {
			showError(t('forms', 'This share link does not exist anymore'))
			return
		}

		const { questions, validAnswerIds, unanswered } = options.getLinkContent()
		const incomplete = options
			.getForm()
			.questions.find((question) =>
				canChangeReadOnly.value
					? readOnlyIds.value.has(question.id)
						&& !validAnswerIds.has(question.id)
					: share?.invalidReadOnlyAnswers?.includes(question.id),
			)
		if (incomplete) {
			const question = incomplete.text || t('forms', 'Untitled question')
			showError(
				canChangeReadOnly.value
					? t(
							'forms',
							'Enter a valid answer for "{question}" or turn off read-only.',
							{ question },
							{ escape: false, sanitize: false },
						)
					: t(
							'forms',
							'The read-only answer to "{question}" is not valid anymore. Only someone who can edit the link can change it, and not while the form is locked or archived.',
							{ question },
							{ escape: false, sanitize: false },
						),
			)
			idsToCorrect.value = new Set(idsToCorrect.value).add(incomplete.id)
			await options.goToPageOf(incomplete)
			if (canChangeReadOnly.value) {
				await options.validateQuestion(incomplete.id)
			}
			return
		}

		const invalid = questions.find((question) => {
			const answer = answers.value[question.id]
			return (
				Array.isArray(answer)
				&& hasValues(answer)
				&& !(isHidden(question)
					? validAnswerIds.has(question.id)
					: isPrefillableAnswer(question, answer))
			)
		})
		if (invalid) {
			showError(
				t(
					'forms',
					'Correct or remove the answer to "{question}", a link cannot fill it in.',
					{ question: invalid.text },
					{ escape: false, sanitize: false },
				),
			)
			await options.goToPageOf(invalid)
			return
		}

		const stored = JSON.stringify(toTextValues(getStoredReadOnlyAnswers()))
		if (
			!share
			|| !canChangeReadOnly.value
			|| (!share.invalidReadOnlyAnswers?.length
				&& JSON.stringify(getChosenReadOnlyAnswers()) === stored)
		) {
			await copyWithAnswers(event, getEditableAnswers(), unanswered, share)
		} else if (stored === '{}') {
			await saveReadOnlyAnswers(event, false)
		} else {
			copyEvent = event
			showReadOnlyDialog.value = true
		}
	}

	/**
	 * Save the read-only answers on the link being built or on a new one with the same permissions, and copy it
	 *
	 * @param event the event that asked for the link
	 * @param onNewLink whether to create a new link
	 */
	async function saveReadOnlyAnswers(
		event: Event,
		onNewLink: boolean,
	): Promise<void> {
		if (isSavingReadOnly.value) {
			return
		}
		isSavingReadOnly.value = true
		const formId = options.getForm().id
		const share = prefillShare.value!
		const readOnlyAnswers = getChosenReadOnlyAnswers()
		const fragment = getEditableAnswers()
		const { unanswered } = options.getLinkContent()
		const url = generateOcsUrl('apps/forms/api/v3/forms/{id}/shares', {
			id: formId,
		})
		let newShare: FormsShare | null = null
		try {
			if (onNewLink) {
				newShare = OcsResponse2Data<FormsShare>(
					await axios.post(url, {
						shareType: SHARE_TYPES.SHARE_TYPE_LINK,
						permissions: share.permissions,
						readOnlyAnswers,
					}),
				)
			} else {
				await axios.patch(`${url}/${share.id}`, {
					keyValuePairs: { readOnlyAnswers },
				})
			}
		} catch (error) {
			logger.error('Error while saving read-only answers', { error })
			showError(
				getRefusal(error)
					?? (isAxiosError(error) && error.response?.status === 400
						? t(
								'forms',
								'The read-only answers could not be saved. Check that they are complete and valid.',
							)
						: t('forms', 'The read-only answers could not be saved')),
			)
			isSavingReadOnly.value = false
			return
		}
		emitEvent('forms:last-updated:set', formId)

		const form = options.getForm()
		if (form.id !== formId) {
			isSavingReadOnly.value = false
			return
		}
		options.updateForm({
			...form,
			shares: newShare
				? [...form.shares, newShare]
				: form.shares.map((other) =>
						other.id === share.id
							? {
									...other,
									readOnlyAnswers:
										Object.keys(readOnlyAnswers).length > 0
											? readOnlyAnswers
											: null,

									invalidReadOnlyAnswers: [],
								}
							: other,
					),
		})
		if (!isPrefillMode.value) {
			isSavingReadOnly.value = false
			return
		}
		if (newShare) {
			await nextTick()
			await router?.replace({ query: { share: newShare.id } })
		}
		isSavingReadOnly.value = false
		await copyWithAnswers(event, fragment, unanswered, newShare ?? share)
	}

	/**
	 * Buttons for the dialog about changed read-only answers
	 */
	const readOnlyDialogButtons = computed(() => [
		{
			label: t('forms', 'Change this link'),
			callback: () => {
				void saveReadOnlyAnswers(copyEvent, false)
			},
		},
		{
			label: t('forms', 'Create a new link'),
			variant: 'primary' as const,
			callback: () => {
				void saveReadOnlyAnswers(copyEvent, true)
			},
		},
	])

	watch(prefillShareId, (): void => {
		if (isPrefillMode.value) {
			answers.value = Object.fromEntries(
				Object.entries(answers.value).filter(
					([questionId]) => !readOnlyIds.value.has(Number(questionId)),
				),
			)
			loadReadOnlyAnswers()
		}
	})

	return {
		isPrefillMode,
		prefillShareId,
		prefillShare,
		canChangeReadOnly,
		readOnlyIds,
		idsToCorrect,
		showReadOnlyDialog,
		readOnlyDialogButtons,
		isSavingReadOnly,
		hasUnsavedReadOnly,
		canBeReadOnly,
		setReadOnly,
		loadReadOnlyAnswers,
		resetReadOnlyAnswers,
		copyPrefilledLink,
	}
}

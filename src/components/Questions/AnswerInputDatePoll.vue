<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<li class="question__item" @focusout="handleTabbing">
		<div class="question__field">
			<input
				ref="input"
				v-model="localText"
				:aria-label="label"
				:placeholder="label"
				class="question__input"
				:aria-describedby="shownOffset ? offsetId : undefined"
				type="datetime-local"
				@input="debounceOnInput"
				@keydown.enter.prevent="onEnter" />
			<span v-if="shownOffset" :id="offsetId" class="question__timezone"
				>({{ shownOffset }})</span
			>
		</div>

		<div class="option__actions">
			<select
				class="question__default"
				:aria-label="t('forms', 'Default vote')"
				:value="shownDefault"
				@change="onDefaultChange">
				<option value="">{{ t('forms', 'No default') }}</option>
				<option v-for="vote in votes" :key="vote" :value="vote">
					{{ datePollVoteLabel(vote) }}
				</option>
			</select>
			<NcButton
				v-if="!answer.local"
				:aria-label="t('forms', 'Delete answer')"
				variant="tertiary"
				@click="deleteEntry">
				<template #icon>
					<NcIconSvgWrapper :svg="IconDelete" />
				</template>
			</NcButton>
			<NcButton
				v-else
				:aria-label="t('forms', 'Add a new answer option')"
				variant="tertiary"
				:disabled="!canCreateLocalAnswer"
				@click="createLocalAnswer">
				<template #icon>
					<NcIconSvgWrapper :svg="IconPlus" />
				</template>
			</NcButton>
		</div>
	</li>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { DatePollVote, FormsOption } from '../../types/Entities.d.ts'

import IconPlus from '@material-symbols/svg-400/outlined/add.svg?raw'
import IconDelete from '@material-symbols/svg-400/outlined/delete.svg?raw'
import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import debounce from 'debounce'
import PQueue from 'p-queue'
import { computed, defineComponent, markRaw, ref, useId, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { DATEPOLL_VOTES, INPUT_DEBOUNCE_MS } from '../../models/Constants.ts'
import {
	datePollInputToTimestamp,
	datePollSlotOffset,
	datePollTimestampToInput,
	datePollVoteLabel,
} from '../../utils/DatePoll.ts'
import logger from '../../utils/Logger.ts'
import OcsResponse2Data from '../../utils/OcsResponse2Data.ts'

/**
 * Edits one date poll slot. The slot is stored as a Unix timestamp in seconds and edited
 * as a datetime-local value, so the typed hour is the hour in the timezone of the poll.
 */
export default defineComponent({
	name: 'AnswerInputDatePoll',

	components: {
		NcButton,
		NcIconSvgWrapper,
	},

	props: {
		answer: {
			type: Object as PropType<FormsOption>,
			required: true,
		},

		index: {
			type: Number,
			required: true,
		},

		formId: {
			type: Number,
			required: true,
		},

		maxIndex: {
			type: Number,
			required: true,
		},

		optionType: {
			type: String,
			required: true,
		},

		showOffset: {
			type: Boolean,
			default: false,
		},

		timeZone: {
			type: String,
			required: true,
		},

		/**
		 * The default vote of a saved slot. A new slot keeps its own until it is saved.
		 */
		defaultVote: {
			type: String as PropType<DatePollVote | null>,
			default: null,
		},

		votes: {
			type: Array as PropType<DatePollVote[]>,
			required: true,
		},
	},

	emits: [
		'tabbedOut',
		'createAnswer',
		'update:answer',
		'focusNext',
		'delete',
		'defaultVote',
	],

	setup(props, { emit }) {
		// markRaw: PQueue relies on private class fields, which break when Vue wraps it in a reactive proxy
		const queue = ref(markRaw(new PQueue({ concurrency: 1 })))
		const input = ref<HTMLInputElement | null>(null)
		const offsetId = `datepoll-offset-${useId()}`
		const answer = computed(() => props.answer)
		const localText = ref(
			datePollTimestampToInput(answer.value.text ?? '', props.timeZone),
		)
		const chosenDefault = ref<DatePollVote | ''>('')
		const shownDefault = computed(() =>
			answer.value.local ? chosenDefault.value : (props.defaultVote ?? ''),
		)

		watch(
			() => props.votes,
			(votes) => {
				if (chosenDefault.value && !votes.includes(chosenDefault.value)) {
					chosenDefault.value = ''
				}
			},
		)

		/**
		 * Remember the default of a new slot, and store it for a saved slot.
		 *
		 * @param event The change of the default vote
		 */
		const onDefaultChange = (event: Event): void => {
			const select = event.target as HTMLSelectElement
			const vote = (DATEPOLL_VOTES as readonly string[]).includes(select.value)
				? (select.value as DatePollVote)
				: null
			if (answer.value.local) {
				chosenDefault.value = vote ?? ''
				return
			}
			emit('defaultVote', vote)
			// A refused vote, such as one more "yes" than the limit, leaves the stored default unchanged.
			select.value = shownDefault.value
		}

		const shownOffset = computed(() =>
			props.showOffset
				? datePollSlotOffset(
						datePollInputToTimestamp(localText.value, props.timeZone),
						props.timeZone,
					)
				: '',
		)

		const canCreateLocalAnswer = computed(() => {
			return !!datePollInputToTimestamp(localText.value, props.timeZone)
		})

		const label = computed(() => {
			if (answer.value.local) {
				return t('forms', 'Add a date and time')
			}
			return t('forms', 'Option {index}', { index: props.index + 1 })
		})

		watch(
			() => props.answer,
			(newVal: FormsOption) => {
				localText.value = datePollTimestampToInput(
					newVal?.text ?? '',
					props.timeZone,
				)
			},
			{ deep: true },
		)

		watch(
			() => props.timeZone,
			(timeZone) => {
				if (!answer.value.local) {
					localText.value = datePollTimestampToInput(
						answer.value.text ?? '',
						timeZone,
					)
				}
			},
		)

		// As data instead of method, to have a separate debounce per input
		const debounceOnInput = debounce(() => {
			void queue.value.add(() => onInput())
		}, INPUT_DEBOUNCE_MS)

		/**
		 * Moving to the default vote or the add and delete buttons stays inside this slot.
		 *
		 * @param event The focus change
		 */
		const handleTabbing = (event: FocusEvent): void => {
			const next = event.relatedTarget
			if (
				next instanceof Node
				&& event.currentTarget instanceof Node
				&& event.currentTarget.contains(next)
			) {
				return
			}
			emit('tabbedOut', props.optionType)
		}

		const focus = (): void => {
			input.value?.focus()
		}

		/**
		 * Save the slot. An incomplete date is not saved.
		 */
		async function onInput(): Promise<void> {
			if (answer.value.local || !input.value) {
				return
			}

			const stored = datePollInputToTimestamp(
				input.value.value,
				props.timeZone,
			)
			if (stored === '') {
				return
			}

			const answerCopy = { ...answer.value, text: stored }
			await updateAnswer(answerCopy)

			answerCopy.text = datePollInputToTimestamp(
				input.value.value,
				props.timeZone,
			)
			if (answerCopy.text !== '') {
				emit('update:answer', props.index, answerCopy)
			}
		}

		const onEnter = (): void => {
			if (answer.value.local) {
				void createLocalAnswer()
				return
			}
			if (props.index <= props.maxIndex) {
				emit('focusNext', props.index, props.optionType)
			}
		}

		/**
		 * Save the typed slot and add it after the other slots of this editing session.
		 */
		async function createLocalAnswer(): Promise<void> {
			const value = datePollInputToTimestamp(localText.value, props.timeZone)
			if (!value) {
				return
			}

			queue.value.pause()
			try {
				const newAnswer = await createAnswer({
					...answer.value,
					text: value,
					local: false,
				})
				newAnswer.text = value
				if (newAnswer.id) {
					newAnswer.order = Date.now()
				}
				const defaultVote = chosenDefault.value || null
				localText.value = ''
				chosenDefault.value = ''
				emit('createAnswer', props.index, newAnswer, defaultVote)
			} finally {
				// Clear pending update tasks (stale PATCHes) before resuming processing
				queue.value.clear()
				queue.value.start()
			}
		}

		/**
		 * Only the delete button removes a slot. Clearing part of a date with the keyboard empties the field.
		 */
		const deleteEntry = (): void => {
			void queue.value.add(() => {
				emit('delete', props.answer)
				queue.value.pause()
				queue.value.clear()
			})
		}

		/**
		 * @param answer The slot to create
		 * @return The saved slot
		 */
		async function createAnswer(answer: FormsOption): Promise<FormsOption> {
			try {
				const response = await axios.post(
					generateOcsUrl(
						'apps/forms/api/v3/forms/{id}/questions/{questionId}/options',
						{
							id: props.formId,
							questionId: answer.questionId,
						},
					),
					{
						optionTexts: [answer.text],
						optionType: answer.optionType,
					},
				)
				logger.debug('Created date poll slot', { answer })

				delete answer.local
				return (OcsResponse2Data(response) as FormsOption[])[0]
			} catch (error) {
				logger.error('Error while saving date poll slot', { answer, error })
				showError(saveError(error))
			}

			return answer
		}

		/**
		 * @param answer The changed slot
		 */
		async function updateAnswer(answer: FormsOption): Promise<void> {
			try {
				await axios.patch(
					generateOcsUrl(
						'apps/forms/api/v3/forms/{id}/questions/{questionId}/options/{optionId}',
						{
							id: props.formId,
							questionId: answer.questionId,
							optionId: answer.id,
						},
					),
					{
						keyValuePairs: {
							text: answer.text,
						},
					},
				)
				logger.debug('Updated date poll slot', { answer })
			} catch (error) {
				logger.error('Error while saving date poll slot', { answer, error })
				showError(saveError(error))
			}
		}

		/**
		 * The server message for a rejected slot, or the generic save error.
		 *
		 * @param error The failed request
		 */
		function saveError(error: unknown): string {
			const message = (
				error as {
					response?: { data?: { ocs?: { meta?: { message?: string } } } }
				}
			)?.response?.data?.ocs?.meta?.message
			return message || t('forms', 'Error while saving the answer')
		}

		return {
			IconDelete,
			IconPlus,
			canCreateLocalAnswer,
			createLocalAnswer,
			datePollVoteLabel,
			debounceOnInput,
			deleteEntry,
			focus,
			onDefaultChange,
			handleTabbing,
			input,
			label,
			localText,
			offsetId,
			onEnter,
			shownDefault,
			shownOffset,
			t,
		}
	},
})
</script>

<style lang="scss" scoped>
.question__item {
	position: relative;
	display: inline-flex;
	flex-wrap: wrap;
	min-height: var(--default-clickable-area);
	width: 100%;
	padding-block: calc(var(--default-grid-baseline) / 2);

	.option__actions {
		display: flex;
		align-items: center;
		position: absolute;
		gap: var(--default-grid-baseline);
		inset-block-start: calc(var(--default-grid-baseline) / 2);
		inset-inline-end: 12px;
		height: var(--default-clickable-area);
	}

	.question__field {
		position: relative;
		width: calc(100% - 9.5rem - var(--default-clickable-area));
		inset-inline-start: -12px;
		container-type: inline-size;
	}

	.question__default {
		max-width: 9rem;
		margin: 0;
	}

	.question__input {
		width: 100%;
		margin: 0;
		padding-inline-start: 10px !important;

		@supports (-moz-appearance: none) {
			padding-inline-start: 8px !important;
		}

		[data-theme-light] &,
		[data-themes*='light'] & {
			color-scheme: light;
		}

		[data-theme-dark] &,
		[data-themes*='dark'] & {
			color-scheme: dark;
		}

		@media (prefers-color-scheme: light) {
			[data-theme-default] &,
			[data-themes*='default'] & {
				color-scheme: light;
			}
		}

		@media (prefers-color-scheme: dark) {
			[data-theme-default] &,
			[data-themes*='default'] & {
				color-scheme: dark;
			}
		}
	}

	.question__timezone {
		display: block;
		padding-inline-start: calc(3 * var(--default-grid-baseline));
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		white-space: nowrap;
		pointer-events: none;
	}

	@container (width >= 480px) {
		.question__timezone {
			position: absolute;
			inset-block: 0;
			inset-inline-end: calc(
				var(--default-clickable-area) + var(--default-grid-baseline)
			);
			display: flex;
			align-items: center;
			padding-inline-start: 0;
		}
	}
}
</style>

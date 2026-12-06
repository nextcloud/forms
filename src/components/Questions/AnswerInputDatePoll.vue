<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<li class="question__item" @focusout="handleTabbing">
		<NcIconSvgWrapper
			:svg="IconCalendar"
			inline
			class="question__item__pseudoInput" />
		<div class="question__field">
			<input
				ref="input"
				v-model="localText"
				:aria-label="label"
				:placeholder="label"
				class="question__input"
				:class="{ 'question__input--zoned': shownTimeZone }"
				:style="{ '--time-zone-width': `${timeZoneWidth}px` }"
				type="datetime-local"
				@input="debounceOnInput"
				@keydown.enter.prevent="onEnter" />
			<span v-if="shownTimeZone" ref="timeZone" class="question__timezone">{{
				shownTimeZone
			}}</span>
		</div>

		<div class="option__actions">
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
import type { FormsOption } from '../../types/Entities.d.ts'

import IconPlus from '@material-symbols/svg-400/outlined/add.svg?raw'
import IconCalendar from '@material-symbols/svg-400/outlined/calendar_today.svg?raw'
import IconDelete from '@material-symbols/svg-400/outlined/delete.svg?raw'
import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import debounce from 'debounce'
import PQueue from 'p-queue'
import { computed, defineComponent, markRaw, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { INPUT_DEBOUNCE_MS } from '../../models/Constants.ts'
import {
	datePollBrowserTimeZone,
	datePollInputToTimestamp,
	datePollTimestampToInput,
} from '../../utils/DatePoll.ts'
import logger from '../../utils/Logger.ts'
import OcsResponse2Data from '../../utils/OcsResponse2Data.ts'

/**
 * Edits one date poll slot. The slot is stored as a Unix timestamp in seconds and edited
 * as a datetime-local value, so the typed hour is the hour on this computer.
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
	},

	emits: ['tabbedOut', 'createAnswer', 'update:answer', 'focusNext', 'delete'],

	setup(props, { emit }) {
		// markRaw: PQueue relies on private class fields, which break when Vue wraps it in a reactive proxy
		const queue = ref(markRaw(new PQueue({ concurrency: 1 })))
		const input = ref<HTMLInputElement | null>(null)
		const timeZone = ref<HTMLElement | null>(null)
		const timeZoneWidth = ref(0)
		const answer = computed(() => props.answer)
		const localText = ref(datePollTimestampToInput(answer.value.text ?? ''))

		const shownTimeZone = computed(() => {
			const timestamp = datePollInputToTimestamp(localText.value)
			return timestamp
				? datePollBrowserTimeZone(new Date(Number(timestamp) * 1000))
				: ''
		})

		watch(
			[timeZone, shownTimeZone],
			() => {
				timeZoneWidth.value = timeZone.value?.offsetWidth ?? 0
			},
			{ flush: 'post' },
		)

		const canCreateLocalAnswer = computed(() => {
			return !!datePollInputToTimestamp(localText.value)
		})

		const label = computed(() => {
			if (answer.value.local) {
				return t('forms', 'Add a date and time')
			}
			return t('forms', 'Slot {index}', { index: props.index + 1 })
		})

		watch(
			() => props.answer,
			(newVal: FormsOption) => {
				localText.value = datePollTimestampToInput(newVal?.text ?? '')
			},
			{ deep: true },
		)

		// As data instead of method, to have a separate debounce per input
		const debounceOnInput = debounce(() => {
			void queue.value.add(() => onInput())
		}, INPUT_DEBOUNCE_MS)

		const handleTabbing = (): void => {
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

			const stored = datePollInputToTimestamp(input.value.value)
			if (stored === '') {
				return
			}

			const answerCopy = { ...answer.value, text: stored }
			await updateAnswer(answerCopy)

			// Use the current field value, so changes typed while saving are kept
			answerCopy.text = datePollInputToTimestamp(input.value.value)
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
		 *
		 */
		async function createLocalAnswer(): Promise<void> {
			const value = datePollInputToTimestamp(localText.value)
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
				// Stay at the end of this editing session. The saved order is by time and shows after a reload.
				if (newAnswer.id) {
					newAnswer.order = Date.now()
				}
				localText.value = ''
				emit('createAnswer', props.index, newAnswer)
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
			IconCalendar,
			IconDelete,
			IconPlus,
			canCreateLocalAnswer,
			createLocalAnswer,
			debounceOnInput,
			deleteEntry,
			focus,
			handleTabbing,
			input,
			label,
			localText,
			onEnter,
			shownTimeZone,
			t,
			timeZone,
			timeZoneWidth,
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

	&__pseudoInput {
		align-self: flex-start;
		height: var(--default-clickable-area);
		color: var(--color-primary-element);
		margin-inline-start: 2px;
		z-index: 1;
	}

	.option__actions {
		display: flex;
		align-items: center;
		position: absolute;
		gap: var(--default-grid-baseline);
		inset-block-start: 0;
		inset-inline-end: 12px;
		height: var(--default-clickable-area);
	}

	.question__field {
		position: relative;
		width: calc(100% - var(--default-clickable-area));
		inset-inline-start: calc(-1 * var(--default-clickable-area));
		margin-inline-end: -12px;
		container-type: inline-size;
	}

	.question__input {
		width: 100%;
		padding-inline-start: calc(
			var(--default-clickable-area) + var(--default-grid-baseline)
		) !important;
	}

	.question__timezone {
		display: block;
		padding-inline-start: calc(
			var(--default-clickable-area) + var(--default-grid-baseline)
		);
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		white-space: nowrap;
		pointer-events: none;
	}

	@container (width >= 480px) {
		.question__input--zoned {
			padding-inline-end: calc(
				var(--time-zone-width) + 3 * var(--default-grid-baseline)
			) !important;
		}

		.question__timezone {
			position: absolute;
			inset-block: 0;
			inset-inline-end: calc(2 * var(--default-grid-baseline));
			display: flex;
			align-items: center;
			padding-inline-start: 0;
			transform: translateY(1px);
		}
	}
}
</style>

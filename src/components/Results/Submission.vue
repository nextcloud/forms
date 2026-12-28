<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="section submission" @copy="onCopy">
		<div class="submission-head">
			<h3 dir="auto">
				{{ submission.userDisplayName }}
			</h3>
			<NcActions class="submission-menu" forceMenu>
				<NcActionLink
					v-if="canEditSubmission && isOnTeamPage"
					:href="editUrl">
					<template #icon>
						<NcIconSvgWrapper :svg="IconPencil" />
					</template>
					{{ t('forms', 'Edit this response') }}
				</NcActionLink>
				<NcActionRouter
					v-else-if="canEditSubmission"
					:to="{
						name: 'submit',
						params: { hash: formHash, submissionId: submission.id },
					}">
					<template #icon>
						<NcIconSvgWrapper :svg="IconPencil" />
					</template>
					{{ t('forms', 'Edit this response') }}
				</NcActionRouter>
				<NcActionButton
					v-if="canDeleteSubmission"
					class="action--error"
					@click="onDelete">
					<template #icon>
						<NcIconSvgWrapper :svg="IconDelete" />
					</template>
					{{ t('forms', 'Delete this response') }}
				</NcActionButton>
			</NcActions>
		</div>
		<p class="submission-date">
			{{ submissionDateTime }}
		</p>

		<Answer
			v-for="question in answeredQuestions"
			:key="question.id"
			:highlight="highlight"
			:answerText="question.squashedAnswers"
			:answers="question.answers"
			:questionText="question.text"
			:gridCellType="question.gridCellType"
			:gridColumns="question.gridColumns"
			:gridRows="question.gridRows"
			:gridValue="question.gridValue"
			:questionType="question.type" />
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type {
	FormsOption,
	FormsQuestion,
	FormsSubmission,
} from '../../types/Entities.d.ts'

import { t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { generateUrl } from '@nextcloud/router'
import { computed, defineComponent } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActionRouter from '@nextcloud/vue/components/NcActionRouter'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import Answer from './Answer.vue'
import IconDelete from '../../../img/symbols/delete.svg?raw'
import IconPencil from '../../../img/symbols/edit.svg?raw'
import { useIsOnTeamPage } from '../../composables/useTeamPage.ts'
import { OptionType } from '../../models/Constants.ts'
import {
	compareDatePollSlots,
	datePollVoteLabel,
	formatDatePollSlot,
	parseDatePollVotes,
} from '../../utils/DatePoll.ts'

interface AnsweredQuestion {
	id: number
	text: string
	type: string
	squashedAnswers?: string
	answers?: Array<{ id: number; text: string; url?: string }>
	gridValue?: Record<string, string | string[] | Record<string, string | number>>
	gridCellType?: string
	gridRows?: FormsOption[]
	gridColumns?: FormsOption[]
}

export default defineComponent({
	// eslint-disable-next-line vue/multi-word-component-names
	name: 'Submission',

	components: {
		Answer,
		NcIconSvgWrapper,
		NcActions,
		NcActionButton,
		NcActionLink,
		NcActionRouter,
	},

	props: {
		formHash: {
			type: String,
			required: true,
		},

		submission: {
			type: Object as PropType<FormsSubmission>,
			required: true,
		},

		questions: {
			type: Array as PropType<FormsQuestion[]>,
			required: true,
		},

		canDeleteSubmission: {
			type: Boolean,
			required: true,
		},

		canEditSubmission: {
			type: Boolean,
			required: true,
		},

		highlight: {
			type: String,
			default: null,
		},
	},

	emits: ['delete'],

	setup(props, { emit }) {
		// Format submission-timestamp to DateTime
		const submissionDateTime = computed(() => {
			return moment(props.submission.timestamp, 'X').format('LLLL')
		})

		const isOnTeamPage = useIsOnTeamPage()
		const editUrl = computed(() =>
			generateUrl('/apps/forms/{hash}/submit/{id}', {
				hash: props.formHash,
				id: props.submission.id,
			}),
		)

		const serializeNode = (node: Node): string => {
			if (node.nodeType === Node.TEXT_NODE) {
				return node.textContent ?? ''
			}
			if (
				node.nodeType !== Node.ELEMENT_NODE
				&& node.nodeType !== Node.DOCUMENT_FRAGMENT_NODE
			) {
				return ''
			}

			const tag = (node as Element).tagName?.toLowerCase()
			if (tag && ['svg', 'script', 'style'].includes(tag)) {
				return ''
			}
			if (tag === 'br') {
				return '\n'
			}

			const children = Array.from(node.childNodes)
				.map((child) => serializeNode(child))
				.join('')

			if (tag === 'div' && (node as Element).classList?.contains('answer')) {
				const trimmed = children.replace(/\s+$/, '')
				return trimmed ? '\n' + trimmed + '\n' : ''
			}

			const isBlock =
				tag
				&& [
					'div',
					'p',
					'h1',
					'h2',
					'h3',
					'h4',
					'h5',
					'h6',
					'li',
					'td',
					'tr',
					'th',
					'dt',
					'dd',
				].includes(tag)
			if (isBlock) {
				const trimmed = children.replace(/\s+$/, '')
				return trimmed ? trimmed + '\n' : ''
			}

			return children
		}

		/**
		 * Join answered Questions with corresponding answers.
		 * Multiple answers to a question are squashed into one string.
		 *
		 * @return
		 */
		const answeredQuestions = computed<AnsweredQuestion[]>(() => {
			const answeredQuestionsArray: AnsweredQuestion[] = []

			props.questions.forEach((question) => {
				const answers = props.submission.answers.filter(
					(answer) => answer.questionId === question.id,
				)
				if (!answers.length) {
					return // no answers, go to next question
				}

				if (question.type === 'file') {
					answeredQuestionsArray.push({
						id: question.id,
						text: question.text,
						type: question.type,
						answers: answers.map((answer) => ({
							id: answer.id,
							text: answer.text,
							url: answer.fileId
								? generateUrl('/f/{fileId}', {
										fileId: answer.fileId,
									})
								: undefined,
						})),
					})
				} else if (question.type === 'grid') {
					const optionsPerId: Record<number | string, FormsOption> = {}
					;(question.options ?? []).forEach((option) => {
						optionsPerId[option.id] = option
					})
					let squashedAnswers = ''
					const gridValue = answers[0]?.text
						? (JSON.parse(answers[0].text) as Record<
								string,
								string | string[] | Record<string, string | number>
							>)
						: undefined
					if (
						gridValue
						&& question.extraSettings?.questionType === 'radio'
					) {
						for (const key of Object.keys(gridValue)) {
							const selectedValue = gridValue[key]
							if (
								typeof selectedValue !== 'string'
								|| !optionsPerId[key]
								|| !optionsPerId[selectedValue]
							) {
								continue
							}
							squashedAnswers += `${optionsPerId[key].text}: ${optionsPerId[selectedValue].text}\n`
						}
						squashedAnswers = squashedAnswers.trimEnd()
					} else if (
						gridValue
						&& question.extraSettings?.questionType === 'checkbox'
					) {
						for (const key of Object.keys(gridValue)) {
							const selectedValues = gridValue[key]
							if (
								!optionsPerId[key]
								|| !Array.isArray(selectedValues)
							) {
								continue
							}
							const labels = selectedValues
								.filter((optionId) => optionsPerId[String(optionId)])
								.map(
									(optionId) =>
										optionsPerId[String(optionId)].text,
								)
							if (!labels.length) {
								continue
							}
							squashedAnswers += `${optionsPerId[key].text}: ${labels.join(', ')}\n`
						}
						squashedAnswers = squashedAnswers.trimEnd()
					} else if (
						gridValue
						&& question.extraSettings?.questionType === 'number'
					) {
						for (const key of Object.keys(gridValue)) {
							if (!optionsPerId[key]) {
								continue
							}
							const value = gridValue[key]
							squashedAnswers += `${optionsPerId[key].text}: ${String(value)}\n`
						}
						squashedAnswers = squashedAnswers.trimEnd()
					}

					answeredQuestionsArray.push({
						id: question.id,
						text: question.text,
						type: question.type,
						gridValue,
						squashedAnswers,
						gridCellType: question.extraSettings?.questionType,
						gridRows: (question.options ?? []).filter(
							(option) => option.optionType === OptionType.Row,
						),
						gridColumns: (question.options ?? []).filter(
							(option) => option.optionType === OptionType.Column,
						),
					})
				} else if (['date', 'time'].includes(question.type)) {
					const squashedAnswers = answers
						.map((answer) => answer.text)
						.join(' - ')

					answeredQuestionsArray.push({
						id: question.id,
						text: question.text,
						type: question.type,
						squashedAnswers,
					})
				} else if (question.type === 'ranking') {
					const optionsPerId: Record<number | string, FormsOption> = {}
					;(question.options ?? []).forEach((option) => {
						optionsPerId[option.id] = option
					})
					const rankedIds = answers[0]?.text
						? (JSON.parse(answers[0].text) as (string | number)[])
						: []
					const squashedAnswers = rankedIds
						.map((id, index) => {
							const option = optionsPerId[String(id)]
							return option
								? `${index + 1}. ${option.text}`
								: `${index + 1}. ?`
						})
						.join('\n')

					answeredQuestionsArray.push({
						id: question.id,
						text: question.text,
						type: question.type,
						squashedAnswers,
					})
				} else if (question.type === 'datepoll') {
					const votes = parseDatePollVotes(answers[0]?.text)
					const squashedAnswers = [...(question.options ?? [])]
						.sort(compareDatePollSlots)
						.flatMap((option) => {
							const vote = votes[String(option.id)]
							if (!vote) {
								return []
							}
							return [
								`${formatDatePollSlot(option.text)}: ${datePollVoteLabel(vote)}`,
							]
						})
						.join('\n')

					answeredQuestionsArray.push({
						id: question.id,
						text: question.text,
						type: question.type,
						squashedAnswers,
					})
				} else {
					const squashedAnswers = answers
						.map((answer) => answer.text)
						.join('; ')

					answeredQuestionsArray.push({
						id: question.id,
						text: question.text,
						type: question.type,
						squashedAnswers,
					})
				}
			})
			return answeredQuestionsArray
		})

		const onDelete = (): void => {
			emit('delete')
		}

		const onCopy = (event: ClipboardEvent): void => {
			if (!event.clipboardData) {
				return
			}
			const selection = window.getSelection()
			if (!selection || selection.isCollapsed) {
				return
			}
			const fragment = selection.getRangeAt(0).cloneContents()
			const text = serializeNode(fragment).trim()
			if (!text) {
				return
			}
			event.clipboardData.setData('text/plain', text)
			event.preventDefault()
		}

		return {
			IconDelete,
			IconPencil,
			isOnTeamPage,
			editUrl,
			submissionDateTime,
			answeredQuestions,
			onDelete,
			onCopy,
			t,
		}
	},
})
</script>

<style lang="scss" scoped>
.submission {
	padding-inline: var(--default-clickable-area) 16px;

	&-head {
		display: flex;
		align-items: flex-end;

		h3 {
			font-weight: bold;
		}
	}

	&-menu {
		margin: 0 0 12px var(--default-grid-baseline);
		display: inline-block;
	}

	&-date {
		color: var(--color-text-lighter);
		margin-block-start: -8px;
	}
}
</style>

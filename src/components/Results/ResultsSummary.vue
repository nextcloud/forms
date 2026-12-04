<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="section question-summary">
		<component :is="`h${headingLevel}`" dir="auto">
			{{ question.text }}
		</component>
		<p class="question-summary__detail">
			{{ questionTypeLabel }}
		</p>
		<QuestionMedia
			v-if="question.extraSettings?.media?.url"
			:media="question.extraSettings.media"
			readOnly />

		<dl v-if="numericStats" class="question-summary__figures">
			<div>
				<dt>{{ t('forms', 'Answers') }}</dt>
				<dd>{{ formatCount(numericStats.count) }}</dd>
			</div>
			<div>
				<dt>{{ t('forms', 'Average') }}</dt>
				<dd>{{ oneDecimal.format(numericStats.mean) }}</dd>
			</div>
			<div>
				<dt>{{ t('forms', 'Median') }}</dt>
				<dd>{{ formatCount(numericStats.median) }}</dd>
			</div>
			<div v-if="promoterBreakdown" class="question-summary__figures-promoter">
				<dt>
					{{ t('forms', 'Promoter score') }}
					<span class="hidden-visually">
						{{ t('forms', '(promoters − detractors)') }}
					</span>
				</dt>
				<dd>
					<bdi>{{ formatScore(promoterBreakdown.score) }}</bdi>
				</dd>
				<dd class="question-summary__figures-split" aria-hidden="true">
					<span
						v-for="group in promoterGroups"
						v-show="promoterBreakdown.counts[group] > 0"
						:key="group"
						:class="`question-summary__figures-split--${group}`"
						:style="{ flexGrow: promoterBreakdown.counts[group] }" />
				</dd>
				<dd class="question-summary__figures-detail">
					{{
						formatPromoterShares(
							promoterBreakdown.detractors,
							promoterBreakdown.passives,
							promoterBreakdown.promoters,
						)
					}}
				</dd>
			</div>
		</dl>

		<div
			v-if="ratingSummary"
			class="question-summary__rating"
			:style="{ '--rating-color': ratingSummary.icon.color }">
			<p v-if="averageRating" class="question-summary__rating-average">
				<span class="question-summary__rating-icons" aria-hidden="true">
					<span class="question-summary__rating-icons-row">
						<NcIconSvgWrapper
							v-for="level in ratingSummary.highest"
							:key="level"
							:svg="ratingSummary.icon.outline"
							:size="ratingSummary.iconSize"
							inline />
					</span>
					<span
						class="question-summary__rating-icons-row question-summary__rating-icons-row--filled"
						:style="{ width: ratingSummary.fill }">
						<NcIconSvgWrapper
							v-for="level in ratingSummary.highest"
							:key="level"
							:svg="ratingSummary.icon.filled"
							:size="ratingSummary.iconSize"
							inline />
					</span>
				</span>
				<span class="question-summary__rating-score" aria-hidden="true">
					{{ ratingSummary.score }}
				</span>
				<span class="hidden-visually">{{ averageRating }}</span>
			</p>
			<p
				class="question-summary__rating-count"
				:aria-hidden="averageRating ? 'true' : undefined">
				{{ ratingSummary.countText }}
			</p>
			<p
				v-if="ratingSummary.outsideText"
				class="question-summary__rating-count">
				{{ ratingSummary.outsideText }}
			</p>
		</div>

		<!-- Ranking questions: Borda count with average rank -->
		<div v-if="question.type === 'ranking'" class="question-summary__statistic">
			<p class="question-summary__ranking-description">
				{{
					t(
						'forms',
						'Ranked by Borda count: each 1st place receives {n} points, 2nd place {n1} points, and so on. Higher score means more preferred.',
						{
							n: formatCount((question.options ?? []).length),
							n1: formatCount((question.options ?? []).length - 1),
						},
					)
				}}
			</p>
			<ol>
				<li v-for="option in rankingStats" :key="option.id">
					<label :for="`option-${question.id}-${option.id}`">
						<span class="question-summary__statistic-score">
							{{ formatCount(option.bordaTotal) }}
						</span>
						<span class="question-summary__statistic-percentage">
							({{
								t('forms', 'avg. rank {average}', {
									average: option.avgRank,
								})
							}}):
						</span>
						<span
							:class="{
								'question-summary__statistic-text--best':
									option.best,
							}">
							{{ option.text }}
							<span v-if="option.best" class="hidden-visually">
								{{ t('forms', '(top result)') }}
							</span>
						</span>
					</label>
					<meter
						:id="`option-${question.id}-${option.id}`"
						min="0"
						:max="maxBordaScore"
						:value="option.bordaTotal" />
				</li>
			</ol>
		</div>

		<!-- Date poll: yes bar, then the people on each answer -->
		<div v-else-if="question.type === 'datepoll'">
			<ol class="question-summary__statistic">
				<li v-for="slot in datePollStats" :key="slot.optionId">
					<label :for="`datepoll-${question.id}-${slot.optionId}`">
						<span
							:class="{
								'question-summary__statistic-text--best': slot.best,
							}">
							{{ slot.label }}
						</span>
						<span class="hidden-visually">
							{{ slot.yes }} {{ datePollVoteLabel('yes') }}
						</span>
						<span v-if="slot.best" class="hidden-visually">
							{{ t('forms', '(top result)') }}
						</span>
					</label>
					<meter
						:id="`datepoll-${question.id}-${slot.optionId}`"
						min="0"
						:max="datePollMax"
						:value="slot.yes" />
					<div class="datepoll-people">
						<span
							v-for="group in datePollGroups(slot)"
							:key="group.vote"
							class="datepoll-people__group">
							<span>{{ group.count }} {{ group.label }}</span>
							<span class="hidden-visually">
								{{
									group.voters
										.map((voter) => voter.name)
										.join(', ')
								}}
							</span>
							<span
								class="datepoll-people__avatars"
								aria-hidden="true">
								<NcAvatar
									v-for="voter in group.voters"
									:key="voter.submissionId"
									:user="voter.userId"
									:displayName="voter.name"
									:isNoUser="voter.anonymous"
									:size="24"
									disableMenu />
							</span>
						</span>
					</div>
				</li>
			</ol>
		</div>

		<!-- Answers with countable results for visualization -->
		<ol
			v-else-if="answerTypes[question.type].predefined"
			class="question-summary__statistic">
			<li v-for="option in questionOptions" :key="option.id">
				<label :for="`option-${option.questionId}-${option.id}`">
					{{ formatCount(option.count) }}
					<span class="question-summary__statistic-percentage">
						({{ formatPercent(option.percentage) }}):
					</span>
					<span
						:class="{
							'question-summary__statistic-text--best': option.best,
						}">
						{{ option.text }}
						<span v-if="option.best" class="hidden-visually">
							{{ t('forms', '(top result)') }}
						</span>
					</span>
				</label>
				<meter
					:id="`option-${option.questionId}-${option.id}`"
					min="0"
					:max="submissions.length"
					:value="option.count" />
			</li>
		</ol>

		<div v-else-if="question.type === 'grid'">
			<table class="answer-grid">
				<thead>
					<tr>
						<th class="first-column"></th>

						<th v-for="column of gridColumns" :key="column.id">
							{{ column.text }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="row of gridRows" :key="row.id">
						<td class="first-column">{{ row.text }}</td>
						<td v-for="column of gridColumns" :key="column.id">
							<template
								v-if="
									question.extraSettings?.questionType === 'radio'
								">
								{{
									formatCount(
										gridValue[row.id][column.id].answersCount,
									)
								}}
								({{
									formatPercent(
										gridValue[row.id][column.id].percentage,
									)
								}})
							</template>

							<template
								v-if="
									question.extraSettings?.questionType
									=== 'checkbox'
								">
								{{
									formatCount(
										gridValue[row.id][column.id].answersCount,
									)
								}}
								({{
									formatPercent(
										gridValue[row.id][column.id].percentage,
									)
								}})
							</template>

							<template
								v-if="
									question.extraSettings?.questionType === 'number'
								">
								{{ gridValue[row.id][column.id].averageValue }}
							</template>
						</td>
					</tr>
				</tbody>
			</table>
		</div>

		<!-- Text answers are simply listed for now, could be automatically grouped in the future -->
		<ul v-else class="question-summary__text">
			<!-- Do not wrap the following line between tags! `white-space:pre-line` respects `\n` but would produce additional empty first line -->
			<!-- eslint-disable-next-line -->
			<li v-for="(answer, index) in answers" :key="answer.id" dir="auto">
				<template v-if="answer.url">
					<a :href="answer.url" target="_blank">
						<NcIconSvgWrapper :svg="IconFile" inline />
						{{ answer.text }}
					</a>
				</template>
				<template v-else-if="question.type === 'color'">
					<div class="color__result">
						<div
							v-if="answer.id !== 0"
							:style="{ 'background-color': answer.text }"
							:class="
								index === 1
									? 'color__field color__field__first'
									: 'color__field'
							" />
						{{ answer.text }}
					</div>
				</template>
				<template v-else>
					{{ answer.text }}
				</template>
			</li>
		</ul>
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { RatingIcon } from '../../models/RatingIcons.ts'
import type {
	BordaRankStats,
	DatePollCount,
	DatePollVote,
	FormsAnswer,
	FormsQuestion,
	FormsSubmission,
	GridMatrixCell,
	OptionStats,
} from '../../types/Entities.d.ts'

import IconFile from '@material-symbols/svg-400/outlined/draft.svg?raw'
import { getCanonicalLocale, isRTL, n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, defineComponent } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import QuestionMedia from '../Questions/QuestionMedia.vue'
import answerTypes from '../../models/AnswerTypes.ts'
import {
	getLinearScaleDefaultLabels,
	GridCellType,
	LinearScaleType,
	OptionType,
} from '../../models/Constants.ts'
import { getRatingIcon } from '../../models/RatingIcons.ts'
import {
	countDatePollVotes,
	datePollVoteLabel,
	formatDatePollSlot,
	parseDatePollVotes,
} from '../../utils/DatePoll.ts'

const RATING_ICON_SIZE = 28
/**
 * Per rating icon, where to cut it, as a share of its width, so that it looks a quarter, half and three quarters filled
 */
const RATING_ICON_QUARTERS: Record<RatingIcon['id'], [number, number, number]> = {
	star: [0.39, 0.5, 0.63],
	heart: [0.35, 0.5, 0.65],
	thumb: [0.43, 0.57, 0.73],
}

const locale = getCanonicalLocale()
const formatCount = new Intl.NumberFormat(locale).format
const oneDecimal = new Intl.NumberFormat(locale, {
	minimumFractionDigits: 1,
	maximumFractionDigits: 1,
})
const percent = new Intl.NumberFormat(locale, { style: 'percent' })
const signedCount = new Intl.NumberFormat(locale, { signDisplay: 'exceptZero' })

/**
 * Format a percentage from 0 to 100 for the user's locale
 *
 * @param percentage the percentage to format
 */
function formatPercent(percentage: number): string {
	return percent.format(percentage / 100)
}

/**
 * The shares of detractors, passives and promoters as text, e.g. "25% detractors · 25% passives · 50% promoters"
 *
 * @param detractors the share of detractors in percent
 * @param passives the share of passives in percent
 * @param promoters the share of promoters in percent
 */
function formatPromoterShares(
	detractors: number,
	passives: number,
	promoters: number,
): string {
	// TRANSLATORS {detractors}, {passives} and {promoters} are percentages, e.g. "25% detractors · 25% passives · 50% promoters"
	return t(
		'forms',
		'{detractors} detractors · {passives} passives · {promoters} promoters',
		{
			detractors: formatPercent(detractors),
			passives: formatPercent(passives),
			promoters: formatPercent(promoters),
		},
	)
}

/**
 * The promoter score with its sign, e.g. "+11", "0" or "−25"
 *
 * @param score the promoter score
 */
function formatScore(score: number): string {
	return signedCount
		.formatToParts(score)
		.map((part) => (part.type === 'minusSign' ? '−' : part.value))
		.join('')
}

export default defineComponent({
	name: 'ResultsSummary',

	components: {
		NcAvatar,
		NcIconSvgWrapper,
		QuestionMedia,
	},

	props: {
		submissions: {
			type: Array as PropType<FormsSubmission[]>,
			required: true,
		},

		question: {
			type: Object as PropType<FormsQuestion>,
			required: true,
		},

		headingLevel: {
			type: Number,
			default: 3,
		},
	},

	setup(props) {
		const isRating = computed(
			() =>
				props.question.type === 'linearscale'
				&& props.question.extraSettings?.questionType
					=== LinearScaleType.Rating,
		)
		const isPromoter = computed(
			() =>
				props.question.type === 'linearscale'
				&& props.question.extraSettings?.questionType
					=== LinearScaleType.Promoter,
		)

		const questionTypeLabel = computed(() => {
			const label = answerTypes[props.question.type]?.label ?? ''

			if (props.question.type === 'grid') {
				if (
					props.question.extraSettings?.questionType
					=== GridCellType.Checkbox
				) {
					return `${label} (${t('forms', 'Checkbox')})`
				}
				if (
					props.question.extraSettings?.questionType
					=== GridCellType.Number
				) {
					return `${label} (${t('forms', 'Number')})`
				}
				if (
					props.question.extraSettings?.questionType === GridCellType.Radio
				) {
					return `${label} (${t('forms', 'Radio')})`
				}
			}

			if (isRating.value) {
				return `${label} (${t('forms', 'Rating')})`
			}

			if (props.question.type === 'linearscale') {
				const defaultLabels = getLinearScaleDefaultLabels(
					props.question.extraSettings?.questionType,
				)
				const labelLowest =
					props.question.extraSettings?.optionsLabelLowest
					?? defaultLabels.lowest
				const labelHighest =
					props.question.extraSettings?.optionsLabelHighest
					?? defaultLabels.highest
				const optionsLowest =
					props.question.extraSettings?.optionsLowest?.toString() ?? '1'
				const optionsHighest =
					props.question.extraSettings?.optionsHighest?.toString() ?? '5'
				const descriptionParts: string[] = []

				if (labelLowest !== '') {
					descriptionParts.push(`${optionsLowest}: ${labelLowest}`)
				}
				if (labelHighest !== '') {
					descriptionParts.push(`${optionsHighest}: ${labelHighest}`)
				}

				return descriptionParts.length > 0
					? `${label} (${descriptionParts.join(', ')})`
					: label
			}

			return label
		})

		// For countable questions like multiple choice and checkboxes
		const questionOptions = computed<OptionStats[]>(() => {
			// Build list of question options
			let questionOptionsStats: OptionStats[]
			if (props.question.type !== 'linearscale') {
				questionOptionsStats = (props.question.options ?? []).map(
					(option) => ({
						...option,
						count: 0,
						percentage: 0,
					}),
				)
			} else {
				questionOptionsStats = Array.from(
					{
						length:
							(props.question.extraSettings?.optionsHighest ?? 5)
							- (props.question.extraSettings?.optionsLowest ?? 1)
							+ 1,
					},
					(_, i) => ({
						local: false,
						id: i,
						text: (
							i + (props.question.extraSettings?.optionsLowest ?? 1)
						).toString(),
						order: 0,
						questionId: props.question.id,
						optionType: '',
						count: 0,
						percentage: 0,
					}),
				)
			}

			// Also record 'Other'
			if (props.question.extraSettings?.allowOtherAnswer) {
				questionOptionsStats.unshift({
					local: false,
					id: -1,
					text: t('forms', 'Other'),
					order: 0,
					questionId: props.question.id,
					optionType: '',
					count: 0,
					percentage: 0,
				})
			}

			// Also record 'No response'
			questionOptionsStats.unshift({
				local: false,
				id: -2,
				// TRANSLATORS Counts on Results-Summary, how many users did not respond to this question.
				text: t('forms', 'No response'),
				order: 0,
				questionId: props.question.id,
				optionType: '',
				count: 0,
				percentage: 0,
			})

			// Go through submissions to check which options have how many responses
			props.submissions.forEach((submission) => {
				const answers = submission.answers.filter(
					(answer) => answer.questionId === props.question.id,
				)
				if (!answers.length) {
					questionOptionsStats[0].count++
					return
				}

				// Check question options to find which needs to be increased
				answers.forEach((answer) => {
					const optionsStatIndex = questionOptionsStats.findIndex(
						(option) => option.text === answer.text,
					)
					if (optionsStatIndex < 0) {
						if (props.question.extraSettings?.allowOtherAnswer) {
							questionOptionsStats[1].count++
						} else {
							questionOptionsStats.push({
								local: false,
								id: -1 - questionOptionsStats.length,
								text: answer.text,
								order: 0,
								questionId: props.question.id,
								optionType: '',
								count: 1,
								percentage: 0,
							})
						}
					} else {
						questionOptionsStats[optionsStatIndex].count++
					}
				})
			})

			// Sort options by response count
			if (props.question.type !== 'linearscale') {
				questionOptionsStats.sort(
					(object1, object2) => object2.count - object1.count,
				)
			} else {
				// for linear scale questions move the "No response" element to the end
				const noResponse = questionOptionsStats.shift()
				if (noResponse) {
					questionOptionsStats.push(noResponse)
				}
			}

			questionOptionsStats.forEach((questionOptionsStat) => {
				// Fill percentage values
				questionOptionsStat.percentage = Math.round(
					(100 * questionOptionsStat.count) / props.submissions.length,
				)
				// Mark all best results
				const maxCount = Math.max(
					...questionOptionsStats.map((option) => option.count),
				)
				questionOptionsStat.best = questionOptionsStat.count === maxCount
			})

			return questionOptionsStats
		})

		/**
		 * Borda count ranking statistics
		 */
		const rankingStats = computed<BordaRankStats[]>(() => {
			const n = (props.question.options ?? []).length
			const stats: Record<string | number, BordaRankStats> = {}

			for (const opt of props.question.options ?? []) {
				stats[opt.id] = {
					id: opt.id,
					text: opt.text,
					bordaTotal: 0,
					rankSum: 0,
					count: 0,
					avgRank: '-',
				}
			}

			for (const submission of props.submissions) {
				const answer = submission.answers.find(
					(a) => a.questionId === props.question.id,
				)
				if (!answer) continue
				const ranked = JSON.parse(answer.text) as (string | number)[]
				ranked.forEach((optionId, index) => {
					if (stats[optionId]) {
						stats[optionId].bordaTotal += n - index
						stats[optionId].rankSum += index + 1
						stats[optionId].count++
					}
				})
			}

			const result = Object.values(stats)
				.map((s) => ({
					...s,
					avgRank:
						s.count > 0 ? oneDecimal.format(s.rankSum / s.count) : '-',
				}))
				.sort((a, b) => b.bordaTotal - a.bordaTotal)

			// Mark best (highest Borda score)
			if (result.length > 0 && result[0].bordaTotal > 0) {
				const best = result[0].bordaTotal
				result.forEach((o) => {
					o.best = o.bordaTotal === best
				})
			}

			return result
		})

		interface DatePollVoter {
			submissionId: number
			userId: string
			name: string
			anonymous: boolean
		}

		interface DatePollSlotStats extends DatePollCount {
			label: string
			best: boolean
			voters: Record<DatePollVote, DatePollVoter[]>
		}

		const datePollStats = computed<DatePollSlotStats[]>(() => {
			const slots = [...(props.question.options ?? [])].sort(
				(left, right) =>
					Number(left.text) - Number(right.text) || left.id - right.id,
			)
			const counts = countDatePollVotes(
				props.question.id,
				slots,
				props.submissions,
			)
			const votersBySlot = new Map<
				number,
				Record<DatePollVote, DatePollVoter[]>
			>(slots.map((slot) => [slot.id, { yes: [], no: [], maybe: [] }]))

			for (const submission of props.submissions) {
				const answer = submission.answers.find(
					(item) => Number(item.questionId) === props.question.id,
				)
				const stored = parseDatePollVotes(answer?.text)
				const voter: DatePollVoter = {
					submissionId: submission.id,
					userId: submission.userId,
					name:
						submission.userDisplayName
						|| t('forms', 'Anonymous response'),
					anonymous:
						!submission.userId || submission.userId.startsWith('anon-'),
				}
				for (const slot of slots) {
					const vote = stored[String(slot.id)]
					if (!vote) {
						continue
					}
					votersBySlot.get(slot.id)?.[vote].push(voter)
				}
			}

			const maxYes = Math.max(0, ...counts.map((count) => count.yes))

			return counts.map((count) => {
				const voters = votersBySlot.get(count.optionId) ?? {
					yes: [],
					no: [],
					maybe: [],
				}
				return {
					...count,
					yes: voters.yes.length,
					no: voters.no.length,
					maybe: voters.maybe.length,
					label: formatDatePollSlot(count.text),
					best: maxYes > 0 && voters.yes.length === maxYes,
					voters,
				}
			})
		})

		const datePollMax = computed(() => Math.max(props.submissions.length, 1))

		const datePollShowMaybe = computed(
			() =>
				!!props.question.extraSettings?.allowMaybe
				|| datePollStats.value.some((slot) => slot.maybe > 0),
		)

		const datePollGroups = (
			slot: DatePollSlotStats,
		): {
			vote: DatePollVote
			label: string
			count: number
			voters: DatePollVoter[]
		}[] => {
			const votes: DatePollVote[] = datePollShowMaybe.value
				? ['yes', 'no', 'maybe']
				: ['yes', 'no']
			return votes
				.filter((vote) => slot.voters[vote].length > 0)
				.map((vote) => ({
					vote,
					label: datePollVoteLabel(vote),
					count: slot.voters[vote].length,
					voters: slot.voters[vote],
				}))
		}

		const maxBordaScore = computed(
			() => (props.question.options ?? []).length * props.submissions.length,
		)

		const gridColumns = computed(() => {
			return (props.question.options ?? []).filter(
				(option) => option.optionType === OptionType.Column,
			)
		})

		const gridRows = computed(() => {
			return (props.question.options ?? []).filter(
				(option) => option.optionType === OptionType.Row,
			)
		})

		const gridValue = computed<
			Record<string | number, Record<string | number, GridMatrixCell>>
		>(() => {
			const matrix: Record<
				string | number,
				Record<string | number, GridMatrixCell>
			> = {}
			for (const row of gridRows.value) {
				for (const column of gridColumns.value) {
					matrix[row.id] = matrix[row.id] || {}
					matrix[row.id][column.id] = {
						answersCount: 0,
						percentage: 0,
						totalValue: 0,
						averageValue: 0,
					}
				}
			}

			const answersList: FormsAnswer[] = []
			props.submissions.forEach((submission) => {
				submission.answers.forEach((answer) => {
					if (answer.questionId === props.question.id) {
						answersList.push(answer)
					}
				})
			})

			answersList.forEach((answer) => {
				const answerJson = JSON.parse(answer.text)

				if (
					props.question.extraSettings?.questionType === GridCellType.Radio
				) {
					for (const rowId of Object.keys(answerJson)) {
						const columnId = answerJson[rowId]

						if (matrix[rowId]?.[columnId]) {
							matrix[rowId][columnId].answersCount++
						}
					}
				} else if (
					props.question.extraSettings?.questionType
					=== GridCellType.Checkbox
				) {
					for (const rowId of Object.keys(answerJson)) {
						if (!Array.isArray(answerJson[rowId])) {
							continue
						}
						for (const columnId of answerJson[rowId]) {
							if (matrix[rowId]?.[columnId]) {
								matrix[rowId][columnId].answersCount++
							}
						}
					}
				} else if (
					props.question.extraSettings?.questionType
					=== GridCellType.Number
				) {
					for (const rowId of Object.keys(answerJson)) {
						if (!matrix[rowId]) {
							continue
						}
						for (const columnId of Object.keys(answerJson[rowId])) {
							if (answerJson[rowId][columnId] === '') {
								continue
							}

							if (matrix[rowId][columnId]) {
								matrix[rowId][columnId].totalValue += parseFloat(
									answerJson[rowId][columnId],
								)
								matrix[rowId][columnId].answersCount++
							}
						}
					}
				}
			})

			for (const rowId of Object.keys(matrix)) {
				for (const columnId of Object.keys(matrix[rowId])) {
					let totalAnswersCount = props.submissions.length
					if (
						props.question.extraSettings?.questionType
						=== GridCellType.Checkbox
					) {
						totalAnswersCount = Object.entries(matrix[rowId])
							.map(([, cell]) => cell.answersCount)
							.reduce((a, b) => a + b, 0)
					}
					if (totalAnswersCount === 0) {
						totalAnswersCount = 1
					}

					if (!matrix[rowId][columnId].answersCount) {
						matrix[rowId][columnId].answersCount = 0
					}

					matrix[rowId][columnId].percentage = Math.round(
						(100 * matrix[rowId][columnId].answersCount)
							/ totalAnswersCount,
					)

					if (
						props.question.extraSettings?.questionType
							=== GridCellType.Number
						&& matrix[rowId][columnId].answersCount > 0
					) {
						matrix[rowId][columnId].averageValue = oneDecimal.format(
							matrix[rowId][columnId].totalValue
								/ matrix[rowId][columnId].answersCount,
						)
					}
				}
			}

			return matrix
		})

		const ratingSummary = computed(() => {
			if (!isRating.value) {
				return null
			}
			const highest = props.question.extraSettings?.optionsHighest ?? 5
			const rated = questionOptions.value.filter((option) => option.id >= 0)
			const count = rated.reduce((total, option) => total + option.count, 0)
			const sum = rated.reduce(
				(total, option) => total + Number(option.text) * option.count,
				0,
			)
			const average = count === 0 ? 0 : sum / count
			const outside = questionOptions.value
				.filter((option) => option.id < -2)
				.reduce((total, option) => total + option.count, 0)
			const icon = getRatingIcon(props.question.extraSettings?.ratingIcon)
			const quarters = Math.round(average * 4)
			const rest = quarters % 4
			const cuts = RATING_ICON_QUARTERS[icon.id]
			const partial = rest
				? isRTL()
					? 1 - cuts[3 - rest]
					: cuts[rest - 1]
				: 0
			return {
				icon,
				iconSize: RATING_ICON_SIZE,
				highest,
				count,
				average,
				fill: `${(Math.floor(quarters / 4) + partial) * RATING_ICON_SIZE}px`,
				// TRANSLATORS The average rating out of the highest rating, e.g. "3.8 of 5"
				score: t('forms', '{average} of {highest}', {
					average: oneDecimal.format(average),
					highest: formatCount(highest),
				}),
				countText: n('forms', '{count} rating', '{count} ratings', count, {
					count: formatCount(count),
				}),
				outsideText:
					outside === 0
						? ''
						: n(
								'forms',
								'{count} rating outside the scale is not counted',
								'{count} ratings outside the scale are not counted',
								outside,
								{ count: formatCount(outside) },
							),
			}
		})

		const averageRating = computed<string | null>(() => {
			const summary = ratingSummary.value
			if (!summary || summary.count === 0) {
				return null
			}
			return n(
				'forms',
				'Average rating {average} of {highest}, from {count} rating',
				'Average rating {average} of {highest}, from {count} ratings',
				summary.count,
				{
					average: oneDecimal.format(summary.average),
					highest: formatCount(summary.highest),
					count: formatCount(summary.count),
				},
			)
		})

		// For text answers like short answer and long text
		const answers = computed<(FormsAnswer & { url?: string })[]>(() => {
			const answersModels: (FormsAnswer & { url?: string })[] = []

			// Also record 'No response'
			let noResponseCount = 0
			let combinedAnswerId = -1000 // Use negative IDs for combined answers

			// Go through submissions to check which options have how many responses
			props.submissions.forEach((submission) => {
				const answersForQuestion = submission.answers.filter(
					(answer) => answer.questionId === props.question.id,
				)
				if (!answersForQuestion.length) {
					// Record 'No response'
					noResponseCount++
				}

				// Add text answers
				if (
					['date', 'time'].includes(props.question.type)
					&& answersForQuestion.length === 2
				) {
					// Combine the first two answers in order for date range questions
					answersModels.push({
						id: combinedAnswerId--,
						questionId: props.question.id,
						text: `${answersForQuestion[0].text} - ${answersForQuestion[1].text}`,
					})
				} else {
					answersForQuestion.forEach((answer) => {
						if (answer.fileId) {
							answersModels.push({
								...answer,
								url: generateUrl('/f/{fileId}', {
									fileId: answer.fileId,
								}),
							})
						} else {
							answersModels.push(answer)
						}
					})
				}
			})

			// Calculate no response percentage
			const noResponsePercentage = Math.round(
				(100 * noResponseCount) / props.submissions.length,
			)
			answersModels.unshift({
				id: -1,
				questionId: props.question.id,
				text: `${formatCount(noResponseCount)} (${formatPercent(noResponsePercentage)}): ${t('forms', 'No response')}`,
			})

			return answersModels
		})

		/**
		 * The answers to a linear scale question within its scale as each answered value with its
		 * answer count, in ascending order of the values, taken from the bars; empty for other question types.
		 */
		const scaleCounts = computed<Array<{ value: number; count: number }>>(() => {
			if (props.question.type !== 'linearscale') {
				return []
			}
			return questionOptions.value
				.filter((option) => option.id >= 0 && option.count > 0)
				.map((option) => ({
					value: parseFloat(option.text),
					count: option.count,
				}))
				.filter(({ value }) => !isNaN(value))
				.sort((a, b) => a.value - b.value)
		})

		/**
		 * The number of answers within the scale whose value passes a test
		 *
		 * @param test the test for a value, every value without one
		 */
		const countAnswers = (test: (value: number) => boolean = () => true) =>
			scaleCounts.value
				.filter(({ value }) => test(value))
				.reduce((total, { count }) => total + count, 0)

		/**
		 * The value at a position among all answers within the scale in ascending order
		 *
		 * @param position the position, from 0
		 */
		const valueAt = (position: number): number => {
			let seen = 0
			for (const { value, count } of scaleCounts.value) {
				seen += count
				if (position < seen) {
					return value
				}
			}
			return NaN
		}

		/**
		 * Answer count, average and median of a linear scale question;
		 * null without answers and for a rating.
		 */
		const numericStats = computed(() => {
			if (isRating.value) {
				return null
			}
			const count = countAnswers()
			if (count === 0) {
				return null
			}
			const sum = scaleCounts.value.reduce(
				(total, { value, count }) => total + value * count,
				0,
			)

			return {
				count,
				mean: sum / count,
				median:
					(valueAt(Math.floor((count - 1) / 2))
						+ valueAt(Math.floor(count / 2)))
					/ 2,
			}
		})

		/**
		 * Answers per group, detractor, passive and promoter shares in percent and the promoter
		 * score, the difference of the promoter and detractor shares, using the 9-10 / 7-8 / 0-6
		 * split. Null unless the question has the promoter sub type and answers.
		 */
		const promoterBreakdown = computed(() => {
			if (!isPromoter.value) {
				return null
			}
			const total = countAnswers()
			if (total === 0) {
				return null
			}
			const promoters = countAnswers((value) => value >= 9)
			const detractors = countAnswers((value) => value <= 6)
			const passives = total - promoters - detractors
			const share = (count: number) => Math.round((count * 100) / total)
			return {
				counts: { detractors, passives, promoters },
				promoters: share(promoters),
				passives: share(passives),
				detractors: share(detractors),
				score: share(promoters) - share(detractors),
			}
		})

		return {
			IconFile,
			answerTypes,
			numericStats,
			promoterBreakdown,
			questionTypeLabel,
			averageRating,
			ratingSummary,
			questionOptions,
			rankingStats,
			datePollStats,
			datePollMax,
			datePollGroups,
			datePollVoteLabel,
			maxBordaScore,
			gridColumns,
			gridRows,
			gridValue,
			answers,
			formatCount,
			formatPercent,
			formatPromoterShares,
			formatScore,
			promoterGroups: ['detractors', 'passives', 'promoters'] as const,
			oneDecimal,
			t,
		}
	},
})
</script>

<style lang="scss" scoped>
.question-summary {
	container-type: inline-size;
	padding-inline: var(--default-clickable-area) 16px;

	h3,
	h4 {
		font-weight: bold;
	}

	&__detail {
		color: var(--color-text-lighter);
		margin-block-start: -8px;
	}

	&__rating {
		margin-block-start: calc(var(--default-grid-baseline) * 2);

		&-average {
			align-items: center;
			display: flex;
			flex-wrap: wrap;
			gap: calc(var(--default-grid-baseline) * 3);
		}

		&-icons {
			color: var(--rating-color);
			display: inline-flex;
			position: relative;
		}

		&-icons-row {
			color: var(--color-border-maxcontrast);
			display: flex;
			flex-shrink: 0;

			&--filled {
				color: var(--rating-color);
				inset-block-start: 0;
				inset-inline-start: 0;
				overflow: hidden;
				position: absolute;
			}

			:deep(.icon-vue) {
				flex-shrink: 0;
			}
		}

		&-score {
			font-size: 1.5em;
			font-weight: bold;
		}

		&-count {
			color: var(--color-text-maxcontrast);
		}
	}

	&__text,
	&__statistic {
		margin-block-start: 8px;
	}

	&__text {
		list-style-type: initial;

		li {
			padding-block: 4px;
			padding-inline: 0;
			white-space: pre-line;

			&:first-child {
				font-weight: bold;
			}
		}
	}

	&__statistic {
		list-style-type: none;

		li {
			position: relative;
			padding-block: 8px;
			padding-inline: 0;

			label {
				cursor: default;
			}

			.question-summary__ranking-description {
				color: var(--color-text-maxcontrast);
				font-style: italic;
				margin-block-end: 8px;
			}

			.question-summary__statistic-text--best {
				font-weight: bold;
			}

			.question-summary__statistic-percentage {
				color: var(--color-text-maxcontrast);
			}

			meter {
				display: block;
				width: 100%;
				margin-block-start: 4px;
				background: var(--color-background-dark);
				height: calc(var(--border-radius) * 2);
				border-radius: var(--border-radius);

				&::-webkit-meter-bar {
					height: calc(var(--border-radius) * 2);
					background: var(--color-background-dark);
					border-radius: var(--border-radius);
				}

				// The pseudo-classes of -moz and -webkit have to stay separated even with SCSS, otherwise they don’t work
				&::-webkit-meter-optimum-value {
					// TODO switch to old gradient if it becomes available in server
					background: var(--gradient-primary-background);
					border-radius: var(--border-radius);
				}

				&::-moz-meter-bar {
					// TODO switch to old gradient if it becomes available in server
					background: var(--gradient-primary-background);
					border-radius: var(--border-radius);
				}
			}
		}
	}

	@media (forced-colors: active) {
		li meter {
			outline: 1px solid CanvasText;

			&::-webkit-meter-optimum-value {
				background: Highlight;
			}

			&::-moz-meter-bar {
				background: Highlight;
			}
		}
	}

	.color__field {
		width: 100px;
		height: var(--default-clickable-area);
		border-radius: var(--border-radius-element);
		position: relative;
		inset-block-start: 12px;

		&__first {
			margin-block-start: -12px;
		}
	}

	.color__result {
		align-items: baseline;
		display: flex;
		gap: calc(var(--clickable-area-small) / 2);
	}

	.datepoll-people {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-block-start: var(--default-grid-baseline);

		&__group {
			display: flex;
			align-items: center;
			gap: var(--default-grid-baseline);
		}

		&__avatars {
			display: flex;

			:deep(.avatardiv) {
				margin-inline-start: -8px;
				border: 2px solid var(--color-main-background);
			}

			:deep(.avatardiv:first-child) {
				margin-inline-start: 0;
			}
		}
	}

	.answer-grid {
		border-collapse: collapse;
		width: 100%;

		thead tr {
			border-bottom: 2px solid var(--color-border);
		}

		td {
			min-height: 34px;
			min-width: 64px;
			text-align: center;
			padding: 8px 4px;

			.checkbox-radio-switch {
				display: flex;
				justify-content: center;
			}
		}

		th {
			min-height: 44px;
			padding: 8px 4px;
			text-align: center;
		}

		.first-column {
			min-width: 200px;
			text-align: start;
			position: sticky;
			inset-inline-start: 0;
		}
	}
}

.question-summary__figures {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 2);
	grid-template-columns: repeat(3, 1fr);
	margin-block: calc(var(--default-grid-baseline) * 3)
		calc(var(--default-grid-baseline) * 4);
	padding: 0;

	@container (max-width: 375px) {
		grid-template-columns: repeat(2, 1fr);

		> div:nth-child(3) {
			grid-column: span 2;
		}
	}

	> div {
		background-color: var(--color-background-hover);
		border-radius: var(--border-radius-large);
		padding: calc(var(--default-grid-baseline) * 2)
			calc(var(--default-grid-baseline) * 3);
	}

	dt,
	dd {
		display: block;
		width: auto;
		margin: 0;
		padding: 0;
		white-space: normal;
		text-align: start;
	}

	dt {
		color: var(--color-text-maxcontrast);
		font-size: var(--default-font-size);
	}

	dd {
		font-size: 1.5em;
		font-weight: bold;
	}

	> div.question-summary__figures-promoter {
		grid-column: 1 / -1;
	}

	dd.question-summary__figures-detail {
		color: var(--color-text-maxcontrast);
		font-size: var(--default-font-size);
		font-weight: normal;
	}

	dd.question-summary__figures-split {
		border-radius: var(--border-radius-pill);
		display: flex;
		gap: 2px;
		height: calc(var(--default-grid-baseline) * 2);
		margin-block: var(--default-grid-baseline);
		overflow: hidden;

		> span {
			flex-basis: 0;
		}
	}

	.question-summary__figures-split--detractors {
		background-color: var(--color-element-error);
	}

	.question-summary__figures-split--passives {
		background-color: var(--color-element-warning);
	}

	.question-summary__figures-split--promoters {
		background-color: var(--color-element-success);
	}

	@media (forced-colors: active) {
		dd.question-summary__figures-split {
			border: 1px solid CanvasText;
		}

		.question-summary__figures-split--detractors {
			background-color: CanvasText;
		}

		.question-summary__figures-split--passives {
			background-color: GrayText;
		}

		.question-summary__figures-split--promoters {
			background-color: Highlight;
		}
	}
}
</style>

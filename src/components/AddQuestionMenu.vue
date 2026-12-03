<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcActions
		v-model:open="openLocal"
		:container="container"
		:menuName="menuName"
		:aria-label="ariaLabel"
		:variant="variant"
		:primary="primary"
		:wide="wide">
		<template #icon>
			<NcLoadingIcon v-if="isLoadingQuestions" :size="20" />
			<NcIconSvgWrapper v-else :svg="IconPlus" />
		</template>

		<template v-if="!activeQuestionType">
			<template v-for="group in groups" :key="group.name">
				<NcActionCaption :name="group.name" />
				<NcActionButton
					v-for="(answer, type) in group.answerTypes"
					:key="answer.label"
					:closeAfterClick="!hasSubtypes(answer)"
					:disabled="isLoadingQuestions"
					:isMenu="hasSubtypes(answer)"
					class="question-menu__question"
					@click="onPrimaryClick(answer, type, position)">
					<template #icon>
						<NcIconSvgWrapper :svg="answer.icon" />
					</template>
					{{ answer.label }}
				</NcActionButton>
			</template>
		</template>

		<template v-else>
			<NcActionButton
				:aria-label="backLabel(activeQuestionType)"
				:disabled="isLoadingQuestions"
				class="question-menu__question"
				@click="activeQuestionType = null">
				<template #icon>
					<NcIconSvgWrapper :svg="IconChevronLeft" />
				</template>
				{{ answerTypesFilter[activeQuestionType].label }}
			</NcActionButton>
			<NcActionSeparator />

			<NcActionButton
				v-for="answer in answerTypesFilter[activeQuestionType].subtypes"
				:key="'subtype-' + answer.label"
				closeAfterClick
				:disabled="isLoadingQuestions"
				class="question-menu__question"
				@click="
					onSubtypeClick(
						activeQuestionType,
						answer.extraSettings.questionType ?? null,
						position,
					)
				">
				<template #icon>
					<NcIconSvgWrapper :svg="answer.icon" />
				</template>
				{{ answer.label }}
			</NcActionButton>
		</template>
	</NcActions>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { AnswerTypeConfig } from '../models/AnswerTypes.ts'

import IconPlus from '@material-symbols/svg-400/outlined/add.svg?raw'
import IconChevronLeft from '@material-symbols/svg-400/outlined/chevron_left.svg?raw'
import { t } from '@nextcloud/l10n'
import { computed, defineComponent, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

export default defineComponent({
	name: 'AddQuestionMenu',

	components: {
		NcActions,
		NcActionButton,
		NcActionCaption,
		NcActionSeparator,
		NcIconSvgWrapper,
		NcLoadingIcon,
	},

	props: {
		open: { type: Boolean, default: false },
		container: { type: String, default: 'body' },
		menuName: { type: String, default: null },
		ariaLabel: { type: String, default: null },
		variant: { type: String, default: null },
		primary: { type: Boolean, default: false },
		position: { type: Number, default: null },
		isLoadingQuestions: { type: Boolean, default: false },
		answerTypesFilter: {
			type: Object as PropType<Record<string, AnswerTypeConfig>>,
			required: true,
		},

		hasSubtypes: {
			type: Function as PropType<(answer: AnswerTypeConfig) => boolean>,
			required: true,
		},

		wide: { type: Boolean, default: false },
	},

	emits: ['update:open', 'addQuestion'],

	setup(props, { emit }) {
		const activeQuestionType = ref<string | null>(null)
		const openLocal = ref<boolean>(props.open)

		watch(
			() => props.open,
			(value: boolean) => {
				openLocal.value = value
			},
		)

		watch(openLocal, (value: boolean) => {
			emit('update:open', value)
			if (!value) {
				activeQuestionType.value = null
			}
		})

		const groups = computed(() => {
			const entries = Object.entries(props.answerTypesFilter)
			return [
				{
					name: t('forms', 'Questions'),
					answerTypes: Object.fromEntries(
						entries.filter(([, answer]) => !answer.layout),
					),
				},
				{
					name: t('forms', 'Layout'),
					answerTypes: Object.fromEntries(
						entries.filter(([, answer]) => answer.layout),
					),
				},
			].filter((group) => Object.keys(group.answerTypes).length > 0)
		})

		const onPrimaryClick = (
			answer: AnswerTypeConfig,
			type: string,
			position: number | null,
		) => {
			if (props.hasSubtypes(answer)) {
				activeQuestionType.value = type
				return
			}

			emit('addQuestion', type, null, position)
			openLocal.value = false
		}

		const onSubtypeClick = (
			type: string,
			subtype: string | null,
			position: number | null,
		) => {
			emit('addQuestion', type, subtype, position)
			openLocal.value = false
		}

		/**
		 * Accessible name of the entry that leaves the sub types of a question type
		 *
		 * @param type the question type whose sub types are shown
		 */
		const backLabel = (type: string): string => {
			// TRANSLATORS Name of the entry that leaves the sub types of a question type, e.g. "Grid, back to all question types"
			return t(
				'forms',
				'{type}, back to all question types',
				{ type: props.answerTypesFilter[type].label },
				{ escape: false, sanitize: false },
			)
		}

		return {
			activeQuestionType,
			groups,
			openLocal,
			onPrimaryClick,
			onSubtypeClick,
			backLabel,
			IconChevronLeft,
			IconPlus,
		}
	},
})
</script>

<style scoped>
.question-menu__question {
	min-width: 200px;
}
</style>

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

		<template v-if="!activeQuestionType && !activeCategory">
			<NcActionCaption :name="questionLabel" />
			<NcActionButton
				v-for="category in categories"
				:key="category.key"
				:closeAfterClick="false"
				:disabled="isLoadingQuestions"
				isMenu
				class="question-menu__question"
				@click="activeCategory = category.key">
				<template #icon>
					<NcIconSvgWrapper :svg="category.icon" />
				</template>
				{{ category.name }}
			</NcActionButton>

			<NcActionButton
				v-for="[type, answer] in directAnswerTypes"
				:key="answer.label"
				:closeAfterClick="!hasSubtypes(answer)"
				:description="answer.unavailable"
				:disabled="isLoadingQuestions || Boolean(answer.unavailable)"
				:isMenu="hasSubtypes(answer)"
				class="question-menu__question"
				@click="onPrimaryClick(answer, type, position)">
				<template #icon>
					<NcIconSvgWrapper :svg="answer.icon" />
				</template>
				{{ answer.label }}
			</NcActionButton>

			<template v-if="layoutAnswerTypes.length">
				<NcActionCaption :name="layoutLabel" />
				<NcActionButton
					v-for="[type, answer] in layoutAnswerTypes"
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

			<NcActionSeparator />
			<NcActionButton
				:disabled="isLoadingQuestions"
				class="question-menu__question"
				@click="onCopyQuestions">
				<template #icon>
					<NcIconSvgWrapper :svg="IconLibraryAdd" />
				</template>
				{{ t('forms', 'Copy from another form') }}
			</NcActionButton>
		</template>

		<template v-else-if="activeCategory">
			<NcActionButton
				:aria-label="categoryBackLabel(activeCategory)"
				:disabled="isLoadingQuestions"
				class="question-menu__question"
				@click="activeCategory = null">
				<template #icon>
					<NcIconSvgWrapper :svg="IconChevronLeft" />
				</template>
				{{ activeCategoryName }}
			</NcActionButton>
			<NcActionSeparator />

			<NcActionButton
				v-for="[type, answer] in activeCategoryAnswerTypes"
				:key="answer.label"
				closeAfterClick
				:disabled="isLoadingQuestions"
				class="question-menu__question"
				@click="onPrimaryClick(answer, type, position)">
				<template #icon>
					<NcIconSvgWrapper :svg="answer.icon" />
				</template>
				{{ answer.label }}
			</NcActionButton>
		</template>

		<template v-else-if="activeQuestionType">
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

import { t } from '@nextcloud/l10n'
import { computed, defineComponent, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import IconPlus from '../../img/symbols/add.svg?raw'
import IconChevronLeft from '../../img/symbols/chevron_left.svg?raw'
import IconLibraryAdd from '../../img/symbols/library_add.svg?raw'
import {
	directQuestionTypes,
	questionMenuCategories,
} from './addQuestionMenuConfig.ts'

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

	emits: ['update:open', 'addQuestion', 'copyQuestions'],

	setup(props, { emit }) {
		type MenuCategoryKey = (typeof questionMenuCategories)[number]['key']

		interface MenuCategory {
			key: MenuCategoryKey
			name: string
			icon: string
			answerTypes: [string, AnswerTypeConfig][]
		}

		const activeQuestionType = ref<string | null>(null)
		const activeCategory = ref<MenuCategoryKey | null>(null)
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
				activeCategory.value = null
			}
		})

		/**
		 * Close the menu and ask to copy questions at the position of this menu
		 */
		const onCopyQuestions = (): void => {
			openLocal.value = false
			emit('copyQuestions', props.position)
		}

		const categories = computed<MenuCategory[]>(() => {
			const entries = Object.entries(props.answerTypesFilter)
			return questionMenuCategories.flatMap((category) => {
				const answerTypes = entries.filter(([type]) =>
					category.types.some((item) => item === type),
				)
				const firstAnswer = answerTypes[0]?.[1]
				return firstAnswer
					? [
							{
								key: category.key,
								name: category.name,
								icon: firstAnswer.icon,
								answerTypes,
							},
						]
					: []
			})
		})

		const directAnswerTypes = computed<[string, AnswerTypeConfig][]>(() =>
			directQuestionTypes.flatMap((type) => {
				const answer = props.answerTypesFilter[type]
				return answer ? [[type, answer]] : []
			}),
		)

		const layoutAnswerTypes = computed<[string, AnswerTypeConfig][]>(() =>
			Object.entries(props.answerTypesFilter).filter(
				([, answer]) => answer.layout,
			),
		)

		const activeCategoryAnswerTypes = computed<[string, AnswerTypeConfig][]>(
			() =>
				categories.value.find(
					(category) => category.key === activeCategory.value,
				)?.answerTypes ?? [],
		)

		const activeCategoryName = computed(
			() =>
				categories.value.find(
					(category) => category.key === activeCategory.value,
				)?.name ?? '',
		)

		const questionLabel = t('forms', 'Questions')
		const layoutLabel = t('forms', 'Layout')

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

		const categoryBackLabel = (category: MenuCategoryKey): string =>
			t(
				'forms',
				'{category}, back to all question types',
				{
					category:
						categories.value.find((item) => item.key === category)?.name
						?? '',
				},
				{ escape: false, sanitize: false },
			)

		return {
			activeCategory,
			activeCategoryAnswerTypes,
			activeCategoryName,
			activeQuestionType,
			categories,
			categoryBackLabel,
			directAnswerTypes,
			layoutAnswerTypes,
			questionLabel,
			layoutLabel,
			openLocal,
			onPrimaryClick,
			onSubtypeClick,
			onCopyQuestions,
			backLabel,
			IconChevronLeft,
			IconLibraryAdd,
			IconPlus,
			t,
		}
	},
})
</script>

<style scoped>
.question-menu__question {
	min-width: 200px;
}
</style>

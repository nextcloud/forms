<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog
		:open="open"
		:name="t('forms', 'Import questions')"
		:noClose="importing"
		size="normal"
		@update:open="importing || $emit('update:open', $event)">
		<div class="import">
			<NcLoadingIcon v-if="loadingForms" :size="32" />

			<NcEmptyContent
				v-else-if="otherForms.length === 0"
				:name="t('forms', 'No other forms to import from')">
				<template #description>
					{{
						t(
							'forms',
							'Questions can be imported from any form you are able to edit.',
						)
					}}
				</template>
			</NcEmptyContent>

			<template v-else>
				<label class="import__row">
					<span>{{ t('forms', 'Copy from') }}</span>
					<select :value="selectedFormId ?? ''" @change="onSelectForm">
						<option disabled value="">
							{{ t('forms', 'Choose a form') }}
						</option>
						<option
							v-for="candidate in otherForms"
							:key="candidate.id"
							:value="candidate.id">
							{{ candidate.title || t('forms', 'Untitled form') }}
						</option>
					</select>
				</label>

				<NcLoadingIcon v-if="loadingQuestions" :size="32" />

				<template v-else-if="selectedFormId">
					<p v-if="questions.length === 0" class="import__empty">
						{{ t('forms', 'That form has no questions to copy.') }}
					</p>
					<template v-else>
						<NcCheckboxRadioSwitch
							:modelValue="allChosen"
							@update:modelValue="onToggleAll">
							{{ t('forms', 'Select all') }}
						</NcCheckboxRadioSwitch>
						<ul class="import__list">
							<li v-for="question in questions" :key="question.id">
								<NcCheckboxRadioSwitch
									:modelValue="chosen.includes(question.id)"
									@update:modelValue="
										onToggle(question.id, $event)
									">
									{{
										question.text
										|| t('forms', 'Untitled question')
									}}
									<span class="import__type">
										{{ typeLabel(question.type) }}
									</span>
								</NcCheckboxRadioSwitch>
							</li>
						</ul>
						<p
							v-if="chosen.length > maxCopiedQuestions"
							class="import__empty">
							{{
								t(
									'forms',
									'You can copy at most {max} questions at once.',
									{ max: maxCopiedQuestions },
								)
							}}
						</p>
						<label v-if="targetSections.length > 0" class="import__row">
							<span>{{ t('forms', 'Paste into') }}</span>
							<select v-model="targetSectionIndex">
								<option
									v-for="section in targetSections"
									:key="section.index"
									:value="section.index">
									{{ section.label }}
								</option>
							</select>
						</label>
					</template>
				</template>
			</template>
		</div>

		<template #actions>
			<NcButton
				:disabled="
					chosen.length === 0
					|| chosen.length > maxCopiedQuestions
					|| importing
				"
				variant="primary"
				@click="onImport">
				<template v-if="importing" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('forms', 'Copy') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm, FormsQuestion } from '../types/Entities.d.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { showError, showWarning } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import answerTypes from '../models/AnswerTypes.ts'
import { PERMISSION_TYPES } from '../models/Permissions.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'
import { QUESTION_TYPE_SECTION } from '../utils/Sections.ts'

/**
 * Most questions one request can copy, as `Constants::MAX_COPIED_QUESTIONS` on the server
 */
const MAX_COPIED_QUESTIONS = 1000

export default defineComponent({
	name: 'ImportQuestionsDialog',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcDialog,
		NcEmptyContent,
		NcLoadingIcon,
	},

	props: {
		open: {
			type: Boolean,
			default: false,
		},

		formId: {
			type: Number as PropType<number>,
			required: true,
		},

		/**
		 * The questions of the form the questions are copied into, in their order
		 */
		targetQuestions: {
			type: Array as PropType<Pick<FormsQuestion, 'type' | 'text'>[]>,
			default: () => [],
		},

		/**
		 * Index of the section of the form to paste into at first, `null` for the last section
		 */
		initialSectionIndex: {
			type: Number as PropType<number | null>,
			default: null,
		},

		/**
		 * The 1-based position of the first copy in a form without sections, `null` to append the copies
		 */
		insertPosition: {
			type: Number as PropType<number | null>,
			default: null,
		},

		/**
		 * Runs the requests of the import once the pending requests for the questions of the form are done
		 */
		runRequests: {
			type: Function as PropType<<T>(request: () => Promise<T>) => Promise<T>>,
			required: true,
		},
	},

	emits: ['update:open', 'imported', 'reload'],

	setup(props, { emit }) {
		const forms = ref<FormsForm[]>([])
		const questions = ref<FormsQuestion[]>([])
		const chosen = ref<number[]>([])
		const selectedFormId = ref<number | null>(null)
		const loadingForms = ref(false)
		const loadingQuestions = ref(false)
		const importing = ref(false)

		const targetSections = computed(() =>
			props.targetQuestions
				.map((question, index) => ({
					index,
					type: question.type,
					label: question.text || t('forms', 'Untitled section'),
				}))
				.filter(({ type }) => type === QUESTION_TYPE_SECTION),
		)
		const targetSectionIndex = ref<number | null>(
			targetSections.value.find(
				({ index }) => index === props.initialSectionIndex,
			)?.index
				?? targetSections.value.at(-1)?.index
				?? null,
		)

		/**
		 * The 1-based position at the end of the chosen section, or at the insert position in a form without sections unless a section is copied, `null` to append at the end of the form
		 */
		const position = computed<number | null>(() => {
			if (targetSectionIndex.value === null) {
				return questions.value.some(
					({ id, type }) =>
						type === QUESTION_TYPE_SECTION && chosen.value.includes(id),
				)
					? null
					: props.insertPosition
			}
			const next = targetSections.value.find(
				({ index }) => index > targetSectionIndex.value!,
			)
			return next ? next.index + 1 : null
		})

		const otherForms = computed(() =>
			forms.value.filter((form) => form.id !== props.formId),
		)

		const allChosen = computed(
			() =>
				questions.value.length > 0
				&& chosen.value.length === questions.value.length,
		)

		/**
		 * @param type the answer type
		 */
		function typeLabel(type: string): string {
			return answerTypes[type]?.label ?? type
		}

		/**
		 *
		 */
		async function loadForms(): Promise<void> {
			loadingForms.value = true
			try {
				const [owned, shared] = await Promise.all(
					['owned', 'shared'].map((type) =>
						axios.get(
							generateOcsUrl('apps/forms/api/v3/forms?type={type}', {
								type,
							}),
						),
					),
				)
				forms.value = [
					...(OcsResponse2Data<FormsForm[]>(owned) ?? []),
					...(OcsResponse2Data<FormsForm[]>(shared) ?? []).filter((form) =>
						form.permissions?.includes(PERMISSION_TYPES.PERMISSION_EDIT),
					),
				]
			} catch (error) {
				logger.error('Could not load forms to import from', { error })
				showError(t('forms', 'Could not load your forms'))
			} finally {
				loadingForms.value = false
			}
		}

		/**
		 * @param event the select change
		 */
		async function onSelectForm(event: Event): Promise<void> {
			const formId = Number((event.target as HTMLSelectElement).value)
			selectedFormId.value = formId
			chosen.value = []
			loadingQuestions.value = true
			try {
				const response = await axios.get(
					generateOcsUrl('apps/forms/api/v3/forms/{id}', { id: formId }),
				)
				if (selectedFormId.value === formId) {
					questions.value = (
						OcsResponse2Data<FormsForm>(response)?.questions ?? []
					).filter(({ type }) => type !== 'datetime')
				}
			} catch (error) {
				if (selectedFormId.value === formId) {
					logger.error('Could not load questions to import', { error })
					showError(
						t('forms', 'Could not load the questions of that form'),
					)
					questions.value = []
				}
			} finally {
				if (selectedFormId.value === formId) {
					loadingQuestions.value = false
				}
			}
		}

		/**
		 * @param questionId the question toggled
		 * @param selected its new state
		 */
		function onToggle(questionId: number, selected: boolean): void {
			chosen.value = selected
				? [...chosen.value, questionId]
				: chosen.value.filter((id) => id !== questionId)
		}

		/**
		 * @param selected whether to select every question
		 */
		function onToggleAll(selected: boolean): void {
			chosen.value = selected ? questions.value.map((q) => q.id) : []
		}

		/**
		 * Copy the chosen questions into the form, after adding a leading section when a section is copied into a form that starts without one.
		 * When the server refuses the copy, the added section is deleted again. When a section was added or the outcome is unknown, the dialog closes and the form is loaded again.
		 */
		async function onImport(): Promise<void> {
			importing.value = true
			const url = generateOcsUrl('apps/forms/api/v3/forms/{id}/questions', {
				id: props.formId,
			})
			const chosenQuestions = questions.value.filter((question) =>
				chosen.value.includes(question.id),
			)
			let addedSection: FormsQuestion | null = null
			let copyPosition = position.value
			const response = await props.runRequests(async () => {
				try {
					if (
						chosenQuestions.some(
							({ type }) => type === QUESTION_TYPE_SECTION,
						)
						&& (props.targetQuestions[0]?.type
							?? chosenQuestions[0].type) !== QUESTION_TYPE_SECTION
					) {
						addedSection = OcsResponse2Data<FormsQuestion>(
							await axios.post(url, {
								type: QUESTION_TYPE_SECTION,
								text: '',
								position: 1,
							}),
						)
						if (copyPosition !== null) {
							copyPosition += 1
						}
					}
					return await axios.post(
						generateOcsUrl(
							'apps/forms/api/v3/forms/{id}/questions/copy',
							{
								id: props.formId,
							},
						),
						{
							fromIds: chosenQuestions.map(({ id }) => id),
							position: copyPosition,
						},
					)
				} catch (error) {
					logger.error('Could not import questions', { error })
					showError(t('forms', 'Could not copy the questions'))
					const rejected =
						isAxiosError(error) && (error.response?.status ?? 500) < 500
					if (rejected && addedSection) {
						await axios
							.delete(
								generateOcsUrl(
									'apps/forms/api/v3/forms/{id}/questions/{questionId}',
									{
										id: props.formId,
										questionId: addedSection.id,
									},
								),
							)
							.catch((deleteError) =>
								logger.error('Could not remove the added section', {
									error: deleteError,
								}),
							)
					}
					if (addedSection || !rejected) {
						emit('update:open', false)
						emit('reload', props.formId)
					}
					return null
				}
			})
			importing.value = false
			if (!response) {
				return
			}

			emit(
				'imported',
				OcsResponse2Data<FormsQuestion[]>(response),
				copyPosition,
				props.formId,
				addedSection,
			)
			emit('update:open', false)
			const adjusted = new Set(
				String(response.headers['x-forms-adjusted'] ?? '')
					.split(',')
					.map((member) => member.split('=')[0].trim()),
			)
			const warnings = [
				adjusted.has('removed-jumps')
					&& t(
						'forms',
						'Jumps to questions that are not in this form were removed. Please review the jumps.',
					),
				adjusted.has('removed-media')
					&& t(
						'forms',
						'Images, videos or audio that could not be copied were removed.',
					),
			].filter(Boolean)
			if (warnings.length > 0) {
				showWarning(warnings.join(' '))
			}
		}

		watch(
			() => props.open,
			(isOpen) => {
				if (isOpen) {
					loadForms()
				}
			},
			{ immediate: true },
		)

		return {
			allChosen,
			chosen,
			maxCopiedQuestions: MAX_COPIED_QUESTIONS,
			importing,
			loadingForms,
			loadingQuestions,
			onImport,
			onSelectForm,
			onToggle,
			onToggleAll,
			otherForms,
			questions,
			selectedFormId,
			t,
			targetSectionIndex,
			targetSections,
			typeLabel,
		}
	},
})
</script>

<style lang="scss" scoped>
.import {
	display: flex;
	flex-direction: column;
	gap: 8px;
	min-height: 120px;

	&__row {
		align-items: center;
		display: flex;
		flex-wrap: wrap;
		gap: 8px;

		select {
			flex: 1 1 12ch;
			min-height: var(--default-clickable-area);
			min-width: 0;
		}
	}

	&__list {
		max-height: 320px;
		overflow-y: auto;
	}

	&__type {
		color: var(--color-text-maxcontrast);
		margin-inline-start: 8px;
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}

	@media (max-width: 512px) {
		&__row {
			align-items: stretch;
			flex-direction: column;

			select {
				flex-basis: auto;
			}
		}
	}
}
</style>

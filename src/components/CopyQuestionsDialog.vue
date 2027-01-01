<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog
		:open="open"
		:name="t('forms', 'Copy from another form')"
		:noClose="copying"
		size="normal"
		@update:open="copying || $emit('update:open', $event)">
		<div class="copy">
			<p class="hidden-visually" role="status">
				{{ status }}
			</p>
			<NcLoadingIcon
				v-if="loadingForms"
				:name="t('forms', 'Loading forms …')"
				:size="32" />

			<NcEmptyContent
				v-else-if="otherForms.length === 0"
				:name="t('forms', 'No other forms to copy from')">
				<template #description>
					{{
						t(
							'forms',
							'Questions can be copied from any form you are able to edit.',
						)
					}}
				</template>
			</NcEmptyContent>

			<template v-else>
				<div
					v-if="otherForms.length === 1"
					:id="formLineId"
					class="copy__row">
					<span>{{ t('forms', 'Copy from') }}</span>
					<span class="copy__value">
						{{ otherForms[0].title || t('forms', 'Untitled form') }}
					</span>
				</div>
				<label v-else class="copy__row">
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

				<NcLoadingIcon
					v-if="loadingQuestions"
					:name="t('forms', 'Loading questions …')"
					:size="32" />

				<template v-else-if="selectedFormId">
					<p v-if="questions.length === 0" class="copy__empty">
						{{ t('forms', 'That form has no questions to copy.') }}
					</p>
					<template v-else>
						<NcCheckboxRadioSwitch
							:modelValue="allChosen"
							:disabled="availableQuestions.length === 0"
							@update:modelValue="onToggleAll">
							{{ t('forms', 'Select all') }}
						</NcCheckboxRadioSwitch>
						<ul class="copy__list">
							<li
								v-for="question in questions"
								:key="question.id"
								:class="{
									'copy__item--nested': nestedIds.has(question.id),
								}">
								<NcCheckboxRadioSwitch
									:modelValue="chosen.includes(question.id)"
									:disabled="
										!availableQuestions.includes(question)
									"
									@update:modelValue="
										onToggle(question.id, $event)
									">
									<span class="copy__label">
										<span>
											{{
												question.text
												|| t('forms', 'Untitled question')
											}}
										</span>
										<span class="copy__type">
											{{
												availableQuestions.includes(question)
													? typeLabel(question.type)
													: teamFolderProblem
											}}
										</span>
									</span>
								</NcCheckboxRadioSwitch>
							</li>
						</ul>
						<p v-if="tooMany" :id="limitId" class="copy__empty">
							{{ limitMessage }}
						</p>
						<div
							v-if="targetSections.length === 1"
							:id="sectionLineId"
							class="copy__row">
							<span>{{ t('forms', 'Paste into') }}</span>
							<span class="copy__value">
								{{ targetSections[0].label }}
							</span>
						</div>
						<label
							v-else-if="targetSections.length > 1"
							class="copy__row">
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
				:disabled="chosen.length === 0 || tooMany || copying"
				:aria-describedby="copyDescription"
				variant="primary"
				@click="onCopy">
				<template v-if="copying" #icon>
					<NcLoadingIcon
						:name="t('forms', 'Copying questions …')"
						:size="20" />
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
import { computed, defineComponent, ref, useId, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import answerTypes from '../models/AnswerTypes.ts'
import {
	getAdjustments,
	getEndOfSection,
	getSectionChoices,
	loadEditableForms,
	MAX_COPIED_QUESTIONS,
} from '../utils/CopyQuestions.ts'
import { getRefusal } from '../utils/getRefusal.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'
import { QUESTION_TYPE_SECTION } from '../utils/Sections.ts'

export default defineComponent({
	name: 'CopyQuestionsDialog',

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
		 * Why the team of the form cannot take file questions, empty if it can or the form has no team
		 */
		teamFolderProblem: {
			type: String,
			default: '',
		},

		/**
		 * Runs the requests of the copy once the pending requests for the questions of the form are done
		 */
		runRequests: {
			type: Function as PropType<<T>(request: () => Promise<T>) => Promise<T>>,
			required: true,
		},
	},

	emits: ['update:open', 'copied', 'reload'],

	setup(props, { emit }) {
		const forms = ref<FormsForm[]>([])
		const questions = ref<FormsQuestion[]>([])
		const chosen = ref<number[]>([])
		const selectedFormId = ref<number | null>(null)
		const loadingForms = ref(false)
		const loadingQuestions = ref(false)
		const copying = ref(false)
		const limitId = useId()
		const formLineId = useId()
		const sectionLineId = useId()
		const tooMany = computed(() => chosen.value.length > MAX_COPIED_QUESTIONS)
		const limitMessage = computed(() =>
			t('forms', 'You can copy at most {max} questions at once.', {
				max: MAX_COPIED_QUESTIONS,
			}),
		)
		const status = computed(() => {
			if (loadingForms.value) {
				return t('forms', 'Loading forms …')
			}
			if (loadingQuestions.value) {
				return t('forms', 'Loading questions …')
			}
			if (copying.value) {
				return t('forms', 'Copying questions …')
			}
			if (selectedFormId.value && questions.value.length === 0) {
				return t('forms', 'That form has no questions to copy.')
			}
			return tooMany.value ? limitMessage.value : ''
		})

		const targetSections = computed(() =>
			getSectionChoices(props.targetQuestions),
		)

		const otherForms = computed(() =>
			forms.value.filter((form) => form.id !== props.formId),
		)

		/**
		 * IDs of the shown lines that name the only form or section and of the limit message
		 */
		const copyDescription = computed(
			() =>
				[
					otherForms.value.length === 1 && formLineId,
					!loadingQuestions.value
						&& questions.value.length > 0
						&& targetSections.value.length === 1
						&& sectionLineId,
					tooMany.value && limitId,
				]
					.filter(Boolean)
					.join(' ') || undefined,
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
			return getEndOfSection(targetSections.value, targetSectionIndex.value)
		})

		/**
		 * IDs of the questions that follow a section of the chosen form
		 */
		const nestedIds = computed(() => {
			const firstSection = questions.value.findIndex(
				({ type }) => type === 'section',
			)
			return new Set(
				firstSection === -1
					? []
					: questions.value
							.slice(firstSection)
							.filter(({ type }) => type !== 'section')
							.map(({ id }) => id),
			)
		})

		const availableQuestions = computed(() =>
			questions.value.filter(
				({ type }) => !props.teamFolderProblem || type !== 'file',
			),
		)

		const allChosen = computed(
			() =>
				availableQuestions.value.length > 0
				&& chosen.value.length === availableQuestions.value.length,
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
				forms.value = await loadEditableForms()
			} catch (error) {
				logger.error('Could not load forms to copy from', { error })
				showError(t('forms', 'Could not load your forms'))
			} finally {
				loadingForms.value = false
			}
			if (otherForms.value.length === 1) {
				await selectForm(otherForms.value[0].id)
			}
		}

		/**
		 * @param event the select change
		 */
		function onSelectForm(event: Event): Promise<void> {
			return selectForm(Number((event.target as HTMLSelectElement).value))
		}

		/**
		 * Choose the form to copy from and load its questions
		 *
		 * @param formId the ID of the form
		 */
		async function selectForm(formId: number): Promise<void> {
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
					logger.error('Could not load questions to copy', { error })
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
		 * @param selected whether to select every question that can be copied
		 */
		function onToggleAll(selected: boolean): void {
			chosen.value = selected
				? availableQuestions.value.map(({ id }) => id)
				: []
		}

		/**
		 * Copy the chosen questions into the form, after adding a leading section when a section is copied into a form that starts without one.
		 * When the server refuses the copy, the added section is deleted again. When a section was added or the outcome is unknown, the dialog closes and the form is loaded again.
		 */
		async function onCopy(): Promise<void> {
			copying.value = true
			const formId = props.formId
			const url = generateOcsUrl('apps/forms/api/v3/forms/{id}/questions', {
				id: formId,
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
								id: formId,
							},
						),
						{
							fromIds: chosenQuestions.map(({ id }) => id),
							position: copyPosition,
						},
					)
				} catch (error) {
					logger.error('Could not copy questions', { error })
					showError(
						getRefusal(error, [400, 403])
							?? t('forms', 'Could not copy the questions'),
					)
					const rejected =
						isAxiosError(error) && (error.response?.status ?? 500) < 500
					if (rejected && addedSection) {
						await axios
							.delete(
								generateOcsUrl(
									'apps/forms/api/v3/forms/{id}/questions/{questionId}',
									{
										id: formId,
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
						emit('reload', formId)
					}
					return null
				}
			})
			copying.value = false
			if (!response) {
				return
			}

			emit(
				'copied',
				OcsResponse2Data<FormsQuestion[]>(response),
				copyPosition,
				formId,
				addedSection,
			)
			emit('update:open', false)
			const adjusted = getAdjustments(response)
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
			availableQuestions,
			nestedIds,
			chosen,
			copying,
			limitId,
			formLineId,
			sectionLineId,
			copyDescription,
			limitMessage,
			loadingForms,
			loadingQuestions,
			onCopy,
			onSelectForm,
			onToggle,
			onToggleAll,
			otherForms,
			questions,
			selectedFormId,
			status,
			t,
			targetSectionIndex,
			targetSections,
			tooMany,
			typeLabel,
		}
	},
})
</script>

<style lang="scss" scoped>
.copy {
	display: flex;
	flex-direction: column;
	gap: 8px;
	min-height: 120px;

	&__row {
		display: flex;
		flex-direction: column;
		gap: 4px;

		select {
			min-height: var(--default-clickable-area);
			min-width: 0;
		}
	}

	&__value {
		font-weight: bold;
		overflow-wrap: anywhere;
	}

	&__list {
		max-height: 320px;
		overflow-y: auto;
	}

	&__item--nested {
		margin-inline-start: calc(20px + var(--default-grid-baseline));
	}

	&__list :deep(.checkbox-content__wrapper) {
		min-width: 0;
	}

	&__label {
		display: flex;
		flex-wrap: wrap;
		column-gap: calc(2 * var(--default-grid-baseline));
		overflow-wrap: anywhere;
	}

	&__type {
		color: var(--color-text-maxcontrast);
	}

	&__list li:hover &__type,
	&__list li:focus-within &__type {
		color: var(--color-main-text);
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>

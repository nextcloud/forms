<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog
		:open="open"
		:name="t('forms', 'Copy to another form')"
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
				v-else-if="targetForms.length === 0"
				:name="t('forms', 'No other forms to copy to')">
				<template #description>
					{{
						t(
							'forms',
							'Questions can be copied to any form you are able to edit that is not archived.',
						)
					}}
				</template>
			</NcEmptyContent>

			<template v-else>
				<div
					v-if="targetForms.length === 1"
					:id="formLineId"
					class="copy__row">
					<span>{{ t('forms', 'Copy to') }}</span>
					<span class="copy__value">
						{{ targetForms[0].title || t('forms', 'Untitled form') }}
					</span>
				</div>
				<label v-else class="copy__row">
					<span>{{ t('forms', 'Copy to') }}</span>
					<select :value="targetFormId ?? ''" @change="onSelectForm">
						<option disabled value="">
							{{ t('forms', 'Choose a form') }}
						</option>
						<option
							v-for="candidate in targetForms"
							:key="candidate.id"
							:value="candidate.id">
							{{ candidate.title || t('forms', 'Untitled form') }}
						</option>
					</select>
				</label>

				<NcLoadingIcon
					v-if="loadingSections"
					:name="t('forms', 'Loading sections …')"
					:size="32" />

				<div
					v-else-if="sections.length === 1"
					:id="sectionLineId"
					class="copy__row">
					<span>{{ t('forms', 'Paste into') }}</span>
					<span class="copy__value">{{ sections[0].label }}</span>
				</div>
				<label v-else-if="sections.length > 1" class="copy__row">
					<span>{{ t('forms', 'Paste into') }}</span>
					<select v-model="sectionIndex">
						<option
							v-for="section in sections"
							:key="section.index"
							:value="section.index">
							{{ section.label }}
						</option>
					</select>
				</label>
				<p v-if="isRefused" :id="refusalId" class="copy__empty">
					{{ refusal }}
				</p>
			</template>
		</div>

		<template #actions>
			<NcButton
				:disabled="!targetFormId || loadingSections || isRefused || copying"
				:aria-describedby="copyDescription"
				variant="primary"
				@click="onCopy">
				<template v-if="copying" #icon>
					<NcLoadingIcon
						:name="t('forms', 'Copying question …')"
						:size="20" />
				</template>
				{{ t('forms', 'Copy') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { showError, showSuccess, showWarning } from '@nextcloud/dialogs'
import { emit as emitEvent } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, ref, useId, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { FormState } from '../models/Constants.ts'
import {
	getAdjustments,
	getEndOfSection,
	getSectionChoices,
	loadEditableForms,
} from '../utils/CopyQuestions.ts'
import { getRefusal } from '../utils/getRefusal.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

export default defineComponent({
	name: 'CopyToFormDialog',

	components: {
		NcButton,
		NcDialog,
		NcEmptyContent,
		NcLoadingIcon,
	},

	props: {
		open: {
			type: Boolean,
			default: false,
		},

		/**
		 * The id of the form the question belongs to
		 */
		formId: {
			type: Number as PropType<number>,
			required: true,
		},

		/**
		 * The id of the question to copy
		 */
		questionId: {
			type: Number as PropType<number>,
			required: true,
		},

		/**
		 * Whether the question takes files, which a team without a team folder cannot store
		 */
		isFileQuestion: {
			type: Boolean,
			default: false,
		},

		/**
		 * Runs the request of the copy once the pending requests for the question are done
		 */
		runRequests: {
			type: Function as PropType<<T>(request: () => Promise<T>) => Promise<T>>,
			required: true,
		},
	},

	emits: ['update:open'],

	setup(props, { emit }) {
		const forms = ref<FormsForm[]>([])
		const sections = ref<{ index: number; label: string }[]>([])
		const targetFormId = ref<number | null>(null)
		const sectionIndex = ref<number | null>(null)
		const formLineId = useId()
		const sectionLineId = useId()
		const refusalId = useId()
		const refusal = ref('')
		const loadingForms = ref(false)
		const loadingSections = ref(false)
		const copying = ref(false)

		const targetForms = computed(() =>
			forms.value.filter(
				(form) =>
					form.id !== props.formId
					&& form.state !== FormState.FormArchived,
			),
		)

		const isRefused = computed(
			() => props.isFileQuestion && refusal.value !== '',
		)

		/**
		 * IDs of the shown lines that name the only form or section to copy to and why it cannot take the question
		 */
		const copyDescription = computed(
			() =>
				[
					targetForms.value.length === 1 && formLineId,
					!loadingSections.value
						&& sections.value.length === 1
						&& sectionLineId,
					isRefused.value && refusalId,
				]
					.filter(Boolean)
					.join(' ') || undefined,
		)

		const status = computed(() => {
			if (loadingForms.value) {
				return t('forms', 'Loading forms …')
			}
			if (loadingSections.value) {
				return t('forms', 'Loading sections …')
			}
			if (copying.value) {
				return t('forms', 'Copying question …')
			}
			return isRefused.value ? refusal.value : ''
		})

		/**
		 * Load the forms the question can be copied to
		 */
		async function loadForms(): Promise<void> {
			loadingForms.value = true
			try {
				forms.value = await loadEditableForms()
			} catch (error) {
				logger.error('Could not load forms to copy to', { error })
				showError(t('forms', 'Could not load your forms'))
			} finally {
				loadingForms.value = false
			}
			if (targetForms.value.length === 1) {
				await selectForm(targetForms.value[0].id)
			}
		}

		/**
		 * @param event the select change
		 */
		function onSelectForm(event: Event): Promise<void> {
			return selectForm(Number((event.target as HTMLSelectElement).value))
		}

		/**
		 * Choose the form to copy to and load its sections, choosing the last one
		 *
		 * @param formId the ID of the form
		 */
		async function selectForm(formId: number): Promise<void> {
			targetFormId.value = formId
			sections.value = []
			sectionIndex.value = null
			refusal.value = ''
			loadingSections.value = true
			try {
				const response = await axios.get(
					generateOcsUrl('apps/forms/api/v3/forms/{id}', { id: formId }),
				)
				if (targetFormId.value === formId) {
					const target = OcsResponse2Data<FormsForm>(response)
					sections.value = getSectionChoices(target?.questions ?? [])
					if (target?.teamId && !target.hasTeamFolder) {
						refusal.value =
							target.hasTeamFolder === false
								? t('forms', 'File questions need a team folder')
								: t(
										'forms',
										'The team folder is not available at the moment.',
									)
					}
					sectionIndex.value = sections.value.at(-1)?.index ?? null
				}
			} catch (error) {
				if (targetFormId.value === formId) {
					logger.error('Could not load the sections to copy to', { error })
					showError(t('forms', 'Could not load the sections of that form'))
					targetFormId.value = null
				}
			} finally {
				if (targetFormId.value === formId || targetFormId.value === null) {
					loadingSections.value = false
				}
			}
		}

		/**
		 * Copy the question to the end of the chosen section, or to the end of a form without sections
		 */
		async function onCopy(): Promise<void> {
			const target = targetForms.value.find(
				({ id }) => id === targetFormId.value,
			)
			if (!target) {
				return
			}
			copying.value = true
			try {
				const response = await props.runRequests(() =>
					axios.post(
						generateOcsUrl(
							'apps/forms/api/v3/forms/{id}/questions/copy',
							{
								id: target.id,
							},
						),
						{
							fromIds: [props.questionId],
							position:
								sectionIndex.value === null
									? null
									: getEndOfSection(
											sections.value,
											sectionIndex.value,
										),
						},
					),
				)
				emitEvent('forms:last-updated:set', target.id)
				emit('update:open', false)
				const title = target.title || t('forms', 'Untitled form')
				const copied = t('forms', 'Copied to "{title}".', { title })
				const adjusted = getAdjustments(response)
				const warnings = [
					adjusted.has('removed-jumps')
						&& t(
							'forms',
							'Jumps to questions that are not in "{title}" were removed.',
							{ title },
						),
					adjusted.has('removed-media')
						&& t(
							'forms',
							'Images, videos or audio that could not be copied were removed.',
						),
				].filter(Boolean)
				if (warnings.length > 0) {
					showWarning([copied, ...warnings].join(' '))
				} else {
					showSuccess(copied)
				}
			} catch (error) {
				logger.error('Could not copy the question to another form', {
					error,
				})
				showError(
					isAxiosError(error) && error.response?.status === 403
						? t(
								'forms',
								'Could not copy the question, because that form is locked or archived.',
							)
						: (getRefusal(error, [400])
								?? t('forms', 'Could not copy the question')),
				)
			} finally {
				copying.value = false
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
			copying,
			loadingForms,
			loadingSections,
			onCopy,
			onSelectForm,
			sectionIndex,
			sections,
			formLineId,
			isRefused,
			refusal,
			refusalId,
			sectionLineId,
			copyDescription,
			status,
			t,
			targetFormId,
			targetForms,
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

	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>

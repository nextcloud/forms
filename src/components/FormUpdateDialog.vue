<!--
  - SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog
		:name="t('forms', 'Update form from file')"
		:buttons="buttons"
		size="normal"
		@closing="$emit('close')">
		<NcNoteCard v-if="outdated" type="info">
			{{ t('forms', 'The form has changed. Check the changes again.') }}
		</NcNoteCard>
		<p v-if="hasChanges">
			{{
				t(
					'forms',
					'The file replaces the questions and settings of the form. Shares, dates, labels and the confirmation email stay as they are.',
				)
			}}
		</p>
		<p v-else>
			{{ t('forms', 'The form already matches the file.') }}
		</p>

		<section
			v-for="({ heading, items }, index) in blocks"
			:key="heading"
			class="form-update__block">
			<h3 :id="`${id}-${index}`" class="form-update__heading">
				{{ heading }}
			</h3>
			<ul class="form-update__list" :aria-labelledby="`${id}-${index}`">
				<li v-for="(item, itemIndex) in items" :key="itemIndex">
					<bdi>{{ item }}</bdi>
				</li>
			</ul>
		</section>

		<NcNoteCard v-if="warnings.length" type="warning">
			<p v-for="warning in warnings" :key="warning">{{ warning }}</p>
		</NcNoteCard>

		<NcCheckboxRadioSwitch v-if="update.needsConfirmation" v-model="confirmed">
			{{ t('forms', 'Remove the listed questions and answer options') }}
		</NcCheckboxRadioSwitch>

		<div v-if="hasChanges" class="form-update__backup">
			<p>
				{{
					t(
						'forms',
						'You cannot undo the update. To go back later, download the current version now and update the form from that file.',
					)
				}}
			</p>
			<NcButton @click="downloadForm(formId)">
				<template #icon>
					<NcIconSvgWrapper :svg="IconDownload" />
				</template>
				{{ t('forms', 'Download current version') }}
			</NcButton>
		</div>
	</NcDialog>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsFormUpdate } from '../types/Entities.d.ts'
import type { NoticeBlock } from './FormImportNoticeDialog.vue'

import { n, t } from '@nextcloud/l10n'
import { computed, defineComponent, ref, useId } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import IconDownload from '../../img/symbols/download.svg?raw'
import {
	applyUpdate,
	downloadForm,
	getOmissions,
	getSettingNames,
} from '../utils/FormFile.ts'

/**
 * Shows what an update from a form file changes and applies it
 */
export default defineComponent({
	name: 'FormUpdateDialog',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcDialog,
		NcIconSvgWrapper,
		NcNoteCard,
	},

	props: {
		formId: {
			type: Number,
			required: true,
		},

		/** The content of the form file */
		content: {
			type: String,
			required: true,
		},

		/** What the update would change */
		preview: {
			type: Object as PropType<FormsFormUpdate>,
			required: true,
		},
	},

	emits: {
		/**
		 * The dialog was closed
		 *
		 * @param updated Whether the form was updated.
		 */
		close: (updated?: boolean) =>
			updated === undefined || typeof updated === 'boolean',
	},

	setup(props, { emit }) {
		const update = ref(props.preview)
		const outdated = ref(false)
		const confirmed = ref(false)
		const applying = ref(false)

		const hasChanges = computed(
			() => update.value.elements.length + update.value.settings.length > 0,
		)

		const count = (element: string, action: string): number =>
			update.value.elements.filter(
				(entry) =>
					entry.element === element
					&& (entry.actions as string[]).includes(action),
			).length

		const removed = computed(() =>
			update.value.elements.filter(({ actions }) =>
				actions.includes('removed'),
			),
		)

		/**
		 * @param added The number of added elements.
		 * @param restored The number of restored elements.
		 * @param changed The number of changed elements.
		 * @param moved The number of moved elements.
		 * @return The counts as texts, without the ones that are zero.
		 */
		const describeCounts = (
			added: number,
			restored: number,
			changed: number,
			moved: number,
		): string[] => [
			...(added
				? [
						n('forms', '{count} added', '{count} added', added, {
							count: added,
						}),
					]
				: []),
			...(restored
				? [
						n(
							'forms',
							'{count} restored with its answers',
							'{count} restored with their answers',
							restored,
							{ count: restored },
						),
					]
				: []),
			...(changed
				? [
						n('forms', '{count} changed', '{count} changed', changed, {
							count: changed,
						}),
					]
				: []),
			...(moved
				? [
						n('forms', '{count} moved', '{count} moved', moved, {
							count: moved,
						}),
					]
				: []),
		]

		const blocks = computed<NoticeBlock[]>(() => {
			const settingNames = getSettingNames()
			return [
				{
					heading: t('forms', 'Questions'),
					items: describeCounts(
						count('question', 'added'),
						count('question', 'restored'),
						count('question', 'changed'),
						count('question', 'moved'),
					),
				},
				{
					heading: t('forms', 'Answer options'),
					items: describeCounts(
						count('option', 'added'),
						0,
						count('option', 'changed'),
						count('option', 'moved'),
					),
				},
				{
					heading: t('forms', 'Changed form settings'),
					items: update.value.settings.map(
						(key) => settingNames.get(`form.${key}`) ?? key,
					),
				},
				{
					heading: t('forms', 'Removed questions'),
					items: removed.value
						.filter(({ element }) => element === 'question')
						.map(({ text, answerCount }) =>
							answerCount
								? n(
										'forms',
										'{text} ({count} response)',
										'{text} ({count} responses)',
										answerCount,
										{ text, count: answerCount },
										{ escape: false, sanitize: false },
									)
								: text || t('forms', 'Untitled question'),
						),
				},
				{
					heading: t('forms', 'Removed answer options'),
					items: removed.value
						.filter(({ element }) => element === 'option')
						.map(({ text }) => text),
				},
				{
					heading: t('forms', 'Jumps to other questions are removed from'),
					items: update.value.removedJumps.map(
						(text) => text || t('forms', 'Untitled question'),
					),
				},
				...getOmissions(update.value.droppedKeys),
			].filter(({ items }) => items.length)
		})

		const warnings = computed(() => {
			const withAnswers = removed.value.filter(({ hasAnswers }) => hasAnswers)
			const removesOptionOf = (types: string[]) =>
				withAnswers.some(
					({ element, questionType }) =>
						element === 'option' && types.includes(questionType),
				)
			const has = (warning: string) =>
				(update.value.warnings as string[]).includes(warning)
			return [
				withAnswers.some(({ element }) => element === 'question')
					&& t(
						'forms',
						'The answers to removed questions disappear from the results and exports.',
					),
				withAnswers.some(
					({ element, questionType }) =>
						element === 'question' && questionType === 'file',
				)
					&& t(
						'forms',
						'The files uploaded to removed questions are deleted permanently.',
					),
				removesOptionOf(['multiple', 'multiple_unique', 'dropdown'])
					&& t(
						'forms',
						'Answers with a removed option stay in the results, but no longer belong to an option, even if the option is added again.',
					),
				removesOptionOf(['grid', 'ranking', 'datepoll'])
					&& t(
						'forms',
						'Answers to removed rows, columns, ranking items and dates disappear from the results for good.',
					),
				has('anonymousDisabled')
					&& t(
						'forms',
						'New responses are no longer anonymous but stored with the name of the person.',
					),
				has('anonymousEnabled')
					&& t(
						'forms',
						'New responses are anonymous. Names that are already stored stay.',
					),
				has('maxSubmissionsReached')
					&& t(
						'forms',
						'The new maximum number of responses is already reached, so the form accepts no more responses.',
					),
				has('confirmationRecipientRemoved')
					&& t(
						'forms',
						'The confirmation email has no recipient field any more. It must be selected again, also after going back to the current version.',
					),
				has('linkedFileColumnsRemoved')
					&& t(
						'forms',
						'The columns of removed questions disappear from the linked file with the next response.',
					),
			].filter((warning) => warning !== false)
		})

		/**
		 * @return False to keep the dialog open, if the form was not updated.
		 */
		const onApply = async (): Promise<boolean> => {
			applying.value = true
			const newPreview = await applyUpdate(
				props.formId,
				props.content,
				update.value.fingerprint,
				confirmed.value,
			)
			applying.value = false
			if (newPreview === true) {
				emit('close', true)
				return true
			}
			if (newPreview) {
				update.value = newPreview
				outdated.value = true
				confirmed.value = false
			}
			return false
		}

		const buttons = computed(() =>
			hasChanges.value
				? [
						{
							label: t('forms', 'Cancel'),
							callback: () => emit('close'),
						},
						{
							label: t('forms', 'Update form'),
							variant: 'primary' as const,
							disabled:
								applying.value
								|| (update.value.needsConfirmation
									&& !confirmed.value),
							callback: onApply,
						},
					]
				: [{ label: t('forms', 'Close'), callback: () => emit('close') }],
		)

		return {
			IconDownload,
			blocks,
			buttons,
			confirmed,
			downloadForm,
			hasChanges,
			id: useId(),
			outdated,
			t,
			update,
			warnings,
		}
	},
})
</script>

<style scoped>
.form-update__block {
	margin-block: 12px;
}

.form-update__heading {
	margin-block: 0 4px;
	font-size: inherit;
	font-weight: bold;
}

.form-update__list {
	padding-inline-start: 24px;
	list-style: disc;
	overflow-wrap: anywhere;
}

.form-update__backup {
	display: flex;
	flex-direction: column;
	align-items: start;
	gap: 8px;
	margin-block: 12px;
}
</style>

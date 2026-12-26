<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog :name="name" :buttons="buttons" @closing="$emit('close')">
		<p :id="descriptionId">{{ description }}</p>
		<div class="form-file-parts" role="group" :aria-labelledby="descriptionId">
			<NcCheckboxRadioSwitch
				v-for="part in parts"
				:key="part"
				v-model="selected"
				:value="part"
				:disabled="disallowedParts.includes(part)"
				:description="
					disallowedParts.includes(part)
						? t('forms', 'Not allowed on this server')
						: undefined
				"
				name="form-file-parts">
				{{ labels[part] }}
			</NcCheckboxRadioSwitch>
		</div>
	</NcDialog>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormFilePart } from '../utils/FormFile.ts'

import { t } from '@nextcloud/l10n'
import { computed, defineComponent, ref, useId } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'

/**
 * Asks which optional parts of a form file to export or import
 */
export default defineComponent({
	name: 'FormFilePartsDialog',

	components: {
		NcCheckboxRadioSwitch,
		NcDialog,
	},

	props: {
		name: {
			type: String,
			required: true,
		},

		description: {
			type: String,
			required: true,
		},

		/** Label of the button that confirms the choice */
		confirmLabel: {
			type: String,
			required: true,
		},

		/** The parts to choose from */
		parts: {
			type: Array as PropType<FormFilePart[]>,
			required: true,
		},

		/** The parts that are shown but cannot be chosen */
		disallowedParts: {
			type: Array as PropType<FormFilePart[]>,
			default: () => [],
		},
	},

	emits: {
		/**
		 * The dialog was confirmed or cancelled
		 *
		 * @param parts The chosen parts, undefined if the dialog was cancelled.
		 */
		close: (parts?: FormFilePart[]) =>
			parts === undefined || Array.isArray(parts),
	},

	setup(props, { emit }) {
		const selected = ref<FormFilePart[]>([])

		const labels: Record<FormFilePart, string> = {
			confirmationMail: t('forms', 'Confirmation email'),
			datesAndAccess: t(
				'forms',
				'Opening date, expiration date and access of all accounts',
			),

			labels: t('forms', 'Labels'),
		}

		const buttons = computed(() => [
			{
				label: t('forms', 'Cancel'),
				callback: () => emit('close'),
			},
			{
				label: props.confirmLabel,
				variant: 'primary' as const,
				callback: () => emit('close', selected.value),
			},
		])

		return { buttons, descriptionId: useId(), labels, selected, t }
	},
})
</script>

<style scoped>
.form-file-parts {
	margin-block: 12px;
}

/* Keeps the note of a disallowed part readable */
.form-file-parts
	:deep(.checkbox-radio-switch--disabled .checkbox-radio-switch__content) {
	opacity: 1;
	color: var(--color-text-maxcontrast);
}

.form-file-parts
	:deep(.checkbox-radio-switch--disabled .checkbox-radio-switch__icon) {
	opacity: 0.5;
}
</style>

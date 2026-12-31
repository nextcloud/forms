<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog :name :buttons @closing="$emit('close')">
		<NcTextField
			ref="field"
			:label
			:modelValue="text"
			class="manual-copy__field"
			dir="ltr"
			readonly />
	</NcDialog>
</template>

<script lang="ts">
import { t } from '@nextcloud/l10n'
import { defineComponent, onMounted, ref } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'

/**
 * Shows a text that could not be copied, selected to be copied by hand
 */
export default defineComponent({
	name: 'ManualCopyDialog',

	components: {
		NcDialog,
		NcTextField,
	},

	props: {
		/** The heading of the dialog */
		name: {
			type: String,
			required: true,
		},

		/** The label of the text */
		label: {
			type: String,
			required: true,
		},

		/** The text to copy */
		text: {
			type: String,
			required: true,
		},
	},

	emits: ['close'],

	setup(props, { emit }) {
		const field = ref<InstanceType<typeof NcTextField>>()
		const buttons = [
			{
				label: t('forms', 'Close'),
				callback: () => emit('close'),
			},
		]

		onMounted(() => {
			field.value?.focus()
			field.value?.select()
		})

		return { buttons, field }
	},
})
</script>

<style scoped>
.manual-copy__field {
	margin-block: 8px 12px;
}
</style>

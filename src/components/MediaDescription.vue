<!--
  - SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="media-description">
		<NcTextField
			:modelValue="alt ?? ''"
			:label="label"
			:disabled="isDecorative"
			:helperText="
				isImage && !alt && !isDecorative
					? t(
							'forms',
							'Describe the image for people who cannot see it, or mark it as decorative.',
						)
					: undefined
			"
			:maxlength="maxlength"
			@update:modelValue="$emit('update:alt', String($event) || null)" />
		<NcCheckboxRadioSwitch
			v-if="isImage"
			:modelValue="isDecorative"
			@update:modelValue="$emit('update:alt', $event ? '' : null)">
			{{ t('forms', 'The image is only decorative') }}
		</NcCheckboxRadioSwitch>
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'

import { t } from '@nextcloud/l10n'
import { computed, defineComponent } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcTextField from '@nextcloud/vue/components/NcTextField'

/**
 * Edits the description of an image, video or audio item, and whether an image is decorative
 */
export default defineComponent({
	name: 'MediaDescription',

	components: {
		NcCheckboxRadioSwitch,
		NcTextField,
	},

	props: {
		/**
		 * The description, an empty string for a decorative image, or null for none
		 */
		alt: {
			type: String as PropType<string | null>,
			default: null,
		},

		/**
		 * The label of the field
		 */
		label: {
			type: String,
			default: () => t('forms', 'Description for screen readers'),
		},

		/**
		 * Whether the item is an image, which can be decorative
		 */
		isImage: {
			type: Boolean,
			default: false,
		},

		/**
		 * The length limit of the description
		 */
		maxlength: {
			type: Number,
			default: undefined,
		},
	},

	emits: ['update:alt'],

	setup(props) {
		return {
			isDecorative: computed(() => props.isImage && props.alt === ''),
			t,
		}
	},
})
</script>

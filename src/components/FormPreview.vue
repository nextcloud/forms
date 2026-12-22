<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div
		class="form-preview"
		:style="form.color ? { '--form-color': form.color } : undefined"
		aria-hidden="true">
		<img
			v-if="imageSrc && !imageFailed"
			class="form-preview__image"
			:src="imageSrc"
			alt=""
			loading="lazy"
			@error="imageFailed = true" />
		<NcIconSvgWrapper v-else :svg="FormsIcon" :size="40" />
		<slot />
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { computed, defineComponent, ref, watch } from 'vue'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import FormsIcon from '../../img/forms-dark.svg?raw'
import { toMediaSrc } from '../utils/MediaSrc.ts'

export default defineComponent({
	name: 'FormPreview',

	components: {
		NcIconSvgWrapper,
	},

	props: {
		/** The form, with its header image and colour */
		form: {
			type: Object as PropType<Pick<FormsForm, 'color' | 'headerImage'>>,
			required: true,
		},
	},

	setup(props) {
		const imageSrc = computed(() =>
			props.form.headerImage?.url
				? toMediaSrc(props.form.headerImage.url, 'image', { x: 480, y: 270 })
				: null,
		)
		const imageFailed = ref(false)
		watch(imageSrc, () => {
			imageFailed.value = false
		})

		return {
			FormsIcon,
			imageFailed,
			imageSrc,
		}
	},
})
</script>

<style scoped lang="scss">
.form-preview {
	position: relative;
	display: flex;
	align-items: center;
	justify-content: center;
	width: 100%;
	aspect-ratio: 16 / 9;
	overflow: hidden;
	border-radius: var(--border-radius-large);
	background-color: color-mix(
		in srgb,
		var(--form-color, var(--color-primary-element)) 10%,
		var(--color-main-background)
	);
	color: var(--form-color, var(--color-primary-element));

	&__image {
		position: absolute;
		inset: 0;
		width: 100%;
		height: 100%;
		object-fit: cover;
	}
}
</style>

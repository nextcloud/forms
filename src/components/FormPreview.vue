<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div
		class="form-preview"
		:class="{ 'form-preview--thumbnail': thumbnail }"
		:style="form.color ? { '--form-color': form.color } : undefined"
		aria-hidden="true">
		<img
			v-if="imageSrc && !imageFailed"
			class="form-preview__image"
			:class="{
				'form-preview__image--shipped':
					form.headerImage?.library
					&& isShippedHeaderImage(form.headerImage.library),
			}"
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
import {
	HEADER_IMAGE_THUMBNAIL_SIZE,
	isShippedHeaderImage,
	toHeaderImageSrc,
} from '../utils/MediaSrc.ts'

const thumbnailSize = {
	x: HEADER_IMAGE_THUMBNAIL_SIZE,
	y: HEADER_IMAGE_THUMBNAIL_SIZE,
}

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

		/** Show it as a small square beside a text */
		thumbnail: {
			type: Boolean,
			default: false,
		},
	},

	setup(props) {
		const imageSrc = computed(
			() =>
				toHeaderImageSrc(
					props.form.headerImage,
					props.thumbnail ? thumbnailSize : { x: 480, y: 270 },
				) || null,
		)
		const imageFailed = ref(false)
		watch(imageSrc, () => {
			imageFailed.value = false
		})

		return {
			FormsIcon,
			imageFailed,
			imageSrc,
			isShippedHeaderImage,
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

	&--thumbnail {
		--thumbnail-size: calc(var(--default-grid-baseline) * 6);
		overflow: visible;
		width: var(--thumbnail-size);
		height: var(--thumbnail-size);
		margin: calc((var(--default-clickable-area) - var(--thumbnail-size)) / 2);
		border-radius: var(--border-radius);

		> :deep(.icon-vue) {
			min-width: 0;
			min-height: 0;

			svg {
				max-width: calc(var(--thumbnail-size) * 6 / 11);
				max-height: calc(var(--thumbnail-size) * 6 / 11);
			}
		}
	}

	&__image {
		position: absolute;
		inset: 0;
		width: 100%;
		height: 100%;
		border-radius: inherit;
		object-fit: cover;

		&--shipped {
			object-position: 83%;
		}
	}
}
</style>

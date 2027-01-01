<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcEmptyContent
		ref="content"
		class="form-loading"
		role="status"
		tabindex="-1"
		:name="
			failed
				? t('forms', 'An error occurred while loading the form')
				: t(
						'forms',
						'Loading {title} …',
						{ title },
						{ escape: false, sanitize: false },
					)
		"
		:description="failed ? '' : description">
		<template #icon>
			<NcIconSvgWrapper v-if="failed" :svg="FormsIcon" :size="64" />
			<NcLoadingIcon v-else :size="64" />
		</template>
		<template v-if="failed" #action>
			<NcButton variant="primary" @click="onRetry">
				{{ t('forms', 'Try again') }}
			</NcButton>
		</template>
	</NcEmptyContent>
</template>

<script lang="ts">
import type { ComponentPublicInstance } from 'vue'

import { n, t } from '@nextcloud/l10n'
import { computed, defineComponent, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import FormsIcon from '../../img/forms-dark.svg?raw'
import { LARGE_FORM_QUESTIONS } from '../models/Constants.ts'

export default defineComponent({
	name: 'FormLoadingContent',

	components: {
		NcButton,
		NcEmptyContent,
		NcIconSvgWrapper,
		NcLoadingIcon,
	},

	props: {
		/**
		 * Title of the form
		 */
		title: {
			type: String,
			default: '',
		},

		/**
		 * Number of questions, 0 while it is unknown
		 */
		questionCount: {
			type: Number,
			default: 0,
		},

		/**
		 * Whether the form could not be loaded
		 */
		failed: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['retry'],

	setup(props, { emit }) {
		const content = ref<ComponentPublicInstance | null>(null)

		const description = computed(() =>
			props.questionCount >= LARGE_FORM_QUESTIONS
				? n(
						'forms',
						'This form has %n question. Opening it may take some time.',
						'This form has %n questions. Opening it may take some time.',
						props.questionCount,
					)
				: '',
		)

		/**
		 * Load the form again, with the focus on this view as the button disappears
		 */
		const onRetry = (): void => {
			content.value?.$el.focus()
			emit('retry')
		}

		return { content, description, FormsIcon, onRetry, t }
	},
})
</script>

<style scoped>
.form-loading {
	height: 100%;
}
</style>

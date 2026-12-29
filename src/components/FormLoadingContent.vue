<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcEmptyContent
		class="form-loading"
		:name="
			t(
				'forms',
				'Loading {title} …',
				{ title },
				{ escape: false, sanitize: false },
			)
		"
		:description="description">
		<template #icon>
			<NcLoadingIcon :size="64" />
		</template>
	</NcEmptyContent>
</template>

<script lang="ts">
import { n, t } from '@nextcloud/l10n'
import { computed, defineComponent } from 'vue'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { LARGE_FORM_QUESTIONS } from '../models/Constants.ts'

export default defineComponent({
	name: 'FormLoadingContent',

	components: {
		NcEmptyContent,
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
	},

	setup(props) {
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

		return { description, t }
	},
})
</script>

<style scoped>
.form-loading {
	height: 100%;
}
</style>

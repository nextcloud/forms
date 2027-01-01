<!--
  - SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="deleted-question">
		<p :id="textId" class="deleted-question__text" dir="auto">
			{{
				title
					? t(
							'forms',
							'Question "{title}" was deleted',
							{ title },
							{ escape: false, sanitize: false },
						)
					: t('forms', 'Question was deleted')
			}}
		</p>
		<NcButton
			ref="button"
			class="deleted-question__undo"
			variant="secondary"
			:aria-describedby="textId"
			:disabled="disabled"
			@click="$emit('undo')">
			{{ t('forms', 'Undo') }}
		</NcButton>
	</div>
</template>

<script lang="ts">
import type { ComponentPublicInstance } from 'vue'

import { t } from '@nextcloud/l10n'
import { defineComponent, ref, useId } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'

export default defineComponent({
	name: 'DeletedQuestionNotice',

	components: {
		NcButton,
	},

	props: {
		/** The title of the deleted question */
		title: {
			type: String,
			default: '',
		},

		/** Whether the question cannot be restored at the moment */
		disabled: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['undo'],

	setup(props, { expose }) {
		const button = ref<ComponentPublicInstance | null>(null)

		/**
		 * Focus the undo button and scroll it into view, above the button that adds a question
		 */
		const focus = (): void => {
			button.value?.$el?.focus()
			button.value?.$el?.scrollIntoView({ block: 'nearest' })
		}
		expose({ focus })

		return {
			button,
			t,
			textId: useId(),
		}
	},
})
</script>

<style lang="scss" scoped>
.deleted-question {
	position: relative;
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(2 * var(--default-grid-baseline));
	margin-block-start: calc(4 * var(--default-grid-baseline));
	padding-block: var(--default-grid-baseline);
	padding-inline: calc(3 * var(--default-grid-baseline))
		var(--default-grid-baseline);
	border: 1px solid var(--color-border-maxcontrast);
	border-radius: var(--border-radius-large);

	&__text {
		flex: 1 1 160px;
		min-width: 0;
		overflow-wrap: anywhere;
	}

	&__undo {
		scroll-margin-block-end: calc(2 * var(--default-clickable-area));
	}
}
</style>

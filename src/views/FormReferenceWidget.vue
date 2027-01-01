<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div
		class="form-reference"
		role="group"
		:aria-label="title"
		:dir="isRTL() ? 'rtl' : 'ltr'">
		<div class="form-reference__header">
			<FormPreview
				class="form-reference__banner"
				:form="reference"
				:imageSize="{ x: 800, y: 800 }"
				:role="imageDescription ? 'img' : undefined"
				:aria-label="imageDescription"
				:aria-hidden="imageDescription ? undefined : 'true'" />
			<div class="form-reference__summary">
				<a
					class="form-reference__title"
					dir="auto"
					:href="reference.link"
					target="_blank"
					rel="noopener">
					{{ title }}
				</a>
				<div class="form-reference__details">
					<NcUserBubble
						v-if="reference.owner"
						class="form-reference__owner"
						:user="reference.owner.id ?? undefined"
						:displayName="reference.owner.displayName" />
					<span class="form-reference__status">{{ status }}</span>
					<span v-if="reference.responseCount !== null">
						{{ responses }}
					</span>
				</div>
			</div>
		</div>
		<NcRichText
			v-if="reference.description"
			class="form-reference__description"
			dir="auto"
			:text="reference.description"
			useExtendedMarkdown />
		<div v-if="buttons.length" class="form-reference__buttons">
			<NcButton
				v-for="(button, index) in buttons"
				:key="button.href"
				:href="button.href"
				:variant="index === 0 ? 'secondary' : 'tertiary'"
				target="_blank">
				{{ button.label }}
			</NcButton>
		</div>
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormReference } from '../types/FormReference.d.ts'

import { getCanonicalLocale, isRTL, n, t } from '@nextcloud/l10n'
import { computed, defineComponent, onBeforeUnmount, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import NcUserBubble from '@nextcloud/vue/components/NcUserBubble'
import FormPreview from '../components/FormPreview.vue'
import { setHeaderImageVersion } from '../utils/MediaSrc.ts'

interface CardButton {
	label: string
	href: string
}

export default defineComponent({
	name: 'FormReferenceWidget',

	components: {
		FormPreview,
		NcButton,
		NcRichText,
		NcUserBubble,
	},

	props: {
		/** The data of the preview */
		reference: {
			type: Object as PropType<FormReference>,
			required: true,
		},
	},

	setup(props) {
		if (
			props.reference.headerImage?.library
			&& props.reference.headerImageVersion
		) {
			setHeaderImageVersion(
				props.reference.headerImage.library,
				props.reference.headerImageVersion,
			)
		}

		const now = ref(Date.now() / 1000)
		const clock = setInterval(() => {
			now.value = Date.now() / 1000
		}, 30_000)
		onBeforeUnmount(() => clearInterval(clock))

		const title = computed(() => props.reference.title || t('forms', 'New form'))
		const imageDescription = computed(
			() => props.reference.headerImage?.alt || undefined,
		)

		const isClosed = computed(
			() =>
				props.reference.isClosed
				|| (props.reference.expires > 0
					&& props.reference.expires < now.value),
		)
		const isOpened = computed(() => props.reference.opens <= now.value)

		/** Whether the preview is the one of a public link, which has no owner id */
		const isPublic = computed(() => !props.reference.owner?.id)

		/** The address to respond, null while the form or the viewer's earlier response does not allow it */
		const submitLink = computed(() =>
			isOpened.value && !isClosed.value ? props.reference.links.submit : null,
		)

		const status = computed(() => {
			if (props.reference.isArchived) {
				return t('forms', 'Archived')
			}
			if (isClosed.value) {
				return t('forms', 'Closed')
			}
			if (!isOpened.value) {
				return t('forms', 'Opens on {date}', {
					date: formatDate(props.reference.opens),
				})
			}
			if (props.reference.hasResponded && !submitLink.value) {
				return t('forms', 'You have responded')
			}
			if (props.reference.isLimitReached) {
				return t('forms', 'Limit reached')
			}
			if (props.reference.expires > 0) {
				return t('forms', 'Closes on {date}', {
					date: formatDate(props.reference.expires),
				})
			}
			return t('forms', 'Open for responses')
		})

		const responses = computed(() =>
			n(
				'forms',
				'{count} response',
				'{count} responses',
				props.reference.responseCount ?? 0,
				{ count: props.reference.responseCount ?? 0 },
			),
		)

		/** At most two buttons, the one of the linked view first */
		const buttons = computed<CardButton[]>(() => {
			const { links, view } = props.reference
			const respond =
				toButton(t('forms', 'Fill in'), submitLink.value)
				?? toButton(t('forms', 'View your response'), links.response)
			const edit = toButton(t('forms', 'Edit'), links.edit)
			const results = toButton(
				isPublic.value ? t('forms', 'See results') : t('forms', 'Results'),
				links.results,
			)

			let shown = [respond, edit, results]
			if (view === 'edit') {
				shown = [edit, respond, results]
			} else if (view === 'results') {
				shown = [results, respond, edit]
			}
			return shown.filter((button) => button !== null).slice(0, 2)
		})

		/**
		 * @param label the text of the button
		 * @param href the address it opens, null if the viewer cannot open it
		 * @return the button, or null without address
		 */
		function toButton(label: string, href: string | null): CardButton | null {
			return href ? { label, href } : null
		}

		/**
		 * @param timestamp a Unix timestamp in seconds
		 * @return the date and time in the locale of the user
		 */
		function formatDate(timestamp: number): string {
			return new Intl.DateTimeFormat(getCanonicalLocale(), {
				dateStyle: 'medium',
				timeStyle: 'short',
			}).format(timestamp * 1000)
		}

		return {
			buttons,
			imageDescription,
			isRTL,
			responses,
			status,
			title,
		}
	},
})
</script>

<style lang="scss" scoped>
.form-reference {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	box-sizing: border-box;
	width: 100%;
	padding: calc(var(--default-grid-baseline) * 3);
	color: var(--color-main-text);
	white-space: normal;
	text-align: start;

	&__header,
	&__summary {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 2);
		min-width: 0;
	}

	&__banner {
		aspect-ratio: 4 / 1;
	}

	&__header:not(:has(.form-preview__image)) {
		flex-direction: row;
		align-items: flex-start;
		gap: calc(var(--default-grid-baseline) * 3);

		.form-reference__banner {
			flex-shrink: 0;
			width: calc(var(--default-grid-baseline) * 11);
			height: calc(var(--default-grid-baseline) * 11);
			aspect-ratio: auto;

			:deep(svg) {
				max-width: calc(var(--default-grid-baseline) * 6);
				max-height: calc(var(--default-grid-baseline) * 6);
			}
		}

		.form-reference__summary {
			gap: calc(var(--default-grid-baseline) / 2);
		}
	}

	&__title {
		display: -webkit-box;
		align-self: flex-start;
		max-width: 100%;
		overflow: hidden;
		line-clamp: 3;
		-webkit-line-clamp: 3;
		-webkit-box-orient: vertical;
		font-weight: var(--font-weight-heading, bold);
		overflow-wrap: anywhere;
		text-align: start;

		&:hover,
		&:focus {
			text-decoration: underline;
		}
	}

	&__details {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 3);
		color: var(--color-text-maxcontrast);
	}

	&__details &__owner {
		display: flex;
	}

	&__description {
		display: -webkit-box;
		align-self: flex-start;
		max-width: 100%;
		max-height: 2lh;
		overflow: hidden;
		line-clamp: 2;
		-webkit-line-clamp: 2;
		-webkit-box-orient: vertical;

		&:has(:focus-visible) {
			max-height: none;
			line-clamp: none;
			-webkit-line-clamp: none;
		}

		.form-reference & :deep(*) {
			margin: 0;
			font-size: inherit;
			text-align: start;
		}

		:deep(img) {
			max-height: 1lh;
			vertical-align: bottom;
		}
	}

	&__buttons {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
	}
}
</style>

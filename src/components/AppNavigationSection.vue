<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="forms-navigation-section" :data-form-ids="formIds?.join(' ')">
		<h2 :id="headingId" class="forms-navigation-section__heading">
			<button
				v-if="!alwaysOpen"
				ref="toggle"
				type="button"
				class="forms-navigation-section__toggle"
				:aria-expanded="open ? 'true' : 'false'"
				:aria-controls="listId"
				@click="emit('update:open', !open)">
				<span class="forms-navigation-section__name">{{ name }}</span>
				<NcIconSvgWrapper
					class="forms-navigation-section__chevron"
					:class="{
						'forms-navigation-section__chevron--collapsed': !open,
					}"
					:svg="IconChevron" />
			</button>
			<span v-else class="forms-navigation-section__name">{{ name }}</span>
		</h2>
		<NcActions
			v-if="$slots.actions"
			ref="actions"
			class="forms-navigation-section__actions"
			:ariaLabel="actionsName"
			:inline="inlineActions"
			:forceMenu="inlineActions === 0"
			@update:open="emit('update:actionsOpen', $event)">
			<slot name="actions" />
		</NcActions>
	</div>
	<ul
		v-show="open || keepList"
		:id="listId"
		class="forms-navigation-section__list"
		:aria-labelledby="headingId">
		<slot />
	</ul>
</template>

<script setup lang="ts">
import IconChevron from '@material-symbols/svg-400/outlined/keyboard_arrow_up.svg?raw'
import { useId, useTemplateRef } from 'vue'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

withDefaults(
	defineProps<{
		/** Name of the section, also the accessible name of its list */
		name: string
		/** Whether the forms of the section are shown */
		open: boolean
		/** Whether the section is shown open without offering to collapse it */
		alwaysOpen?: boolean
		/** Whether the list stays shown while the section is collapsed, for the forms that stay visible */
		keepList?: boolean
		/** Ids of the forms the section lists, shown or not */
		formIds?: number[]
		/** Accessible name of the menu holding the actions */
		actionsName?: string
		/** Number of actions shown as buttons next to the menu */
		inlineActions?: number
	}>(),
	{ formIds: undefined, actionsName: undefined, inlineActions: 0 },
)

const emit = defineEmits<{
	'update:open': [open: boolean]
	'update:actionsOpen': [open: boolean]
}>()

const toggle = useTemplateRef<HTMLButtonElement>('toggle')
const actions = useTemplateRef<{ $el: HTMLElement }>('actions')

/**
 * Focus the button that opens the menu of the section's actions.
 */
function focusActions(): void {
	actions.value?.$el.querySelector<HTMLElement>('button[aria-expanded]')?.focus()
}

defineExpose({
	/**
	 * Focus the button that collapses the section, or its actions while it cannot be collapsed.
	 */
	focus(): void {
		if (toggle.value) {
			toggle.value.focus()
		} else {
			focusActions()
		}
	},
	focusActions,
})

const id = useId()
const headingId = `${id}-heading`
const listId = `${id}-list`
</script>

<style scoped lang="scss">
.forms-navigation-section {
	display: grid;
	grid-template-columns: 1fr auto calc(
			var(--default-clickable-area) + var(--default-grid-baseline) * 2
		);
	align-items: center;
	margin-block-start: calc(var(--default-grid-baseline) * 2);

	&__heading {
		grid-area: 1 / 1 / 2 / -1;
		display: flex;
		align-items: center;
		min-height: var(--default-clickable-area);
		margin: 0;
		font-size: var(--default-font-size);
		font-weight: bold;
		line-height: var(--default-line-height);
	}

	&__heading &__toggle {
		display: flex;
		align-items: center;
		width: 100%;
		min-height: var(--default-clickable-area);
		margin: 0;
		padding: 0;
		border: none;
		border-radius: var(--border-radius-element);
		background-color: transparent;
		color: inherit;
		font: inherit;
		text-align: start;
		cursor: pointer;

		&:hover {
			background-color: var(--color-background-hover);
		}
	}

	&__name {
		flex: 1 1 auto;
		padding-inline-start: calc(var(--default-grid-baseline) * 4);
	}

	&__toggle &__chevron {
		display: flex;
		align-items: center;
		justify-content: center;
		width: var(--default-clickable-area);
		height: var(--default-clickable-area);
		margin-inline-end: calc(var(--default-grid-baseline) * 2);
		transition: transform var(--animation-quick);

		&--collapsed {
			transform: rotate(180deg);
		}
	}

	&__actions {
		grid-area: 1 / 2;
		z-index: 1;
	}
}

.forms-navigation-section__list {
	&:empty {
		display: none;
	}

	:deep(.list-item-details__extra) {
		margin-inline-end: 0;
	}

	:deep(.list-item-details__indicator) {
		margin-inline-end: 0;
	}
}
</style>

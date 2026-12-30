<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<span v-if="readonly" class="access-menu--readonly">{{ label }}</span>
	<NcActions
		v-else
		class="access-menu"
		:menuName="label"
		size="small"
		variant="tertiary-no-background">
		<template #icon>
			<span class="hidden-visually">{{ shareName }}</span>
			<NcIconSvgWrapper :svg="IconArrowDropDown" :size="20" />
		</template>
		<NcActionCaption :name="t('forms', 'Permissions')" />
		<slot />
	</NcActions>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import IconArrowDropDown from '../../../img/symbols/arrow_drop_down.svg?raw'

defineProps<{
	label: string
	readonly: boolean
	shareName: string
}>()
</script>

<style lang="scss" scoped>
.access-menu {
	max-width: 100%;

	:deep(.action-item__menutoggle) {
		max-width: 100%;
		height: auto;
		min-height: var(--clickable-area-small);
		padding-inline: 0;
		color: var(--color-primary-element);
	}

	:deep(.button-vue__wrapper) {
		flex-direction: row-reverse;
	}

	:deep(.button-vue__text) {
		margin: 0;
		font-weight: normal;
		line-height: 1.2;
		text-align: start;
		white-space: normal;
	}

	&--readonly {
		color: var(--color-text-maxcontrast);
	}
}
</style>

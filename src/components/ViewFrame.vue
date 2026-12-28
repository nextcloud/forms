<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div
		v-if="isOnTeamPage"
		class="app-content"
		role="region"
		:aria-label="pageHeading">
		<slot />
	</div>
	<NcAppContent v-else :pageHeading="pageHeading">
		<slot />
	</NcAppContent>
</template>

<script setup lang="ts">
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import { useIsOnTeamPage } from '../composables/useTeamPage.ts'

defineProps<{
	pageHeading: string
}>()

const isOnTeamPage = useIsOnTeamPage()
</script>

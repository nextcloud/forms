<!--
  - SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcContent appName="forms" :class="{ 'app-forms-embedded': isEmbedded }">
		<PublicSummary
			v-if="isSummary"
			:form="form"
			:shareHash="shareHash"
			:formUrl="formUrl"
			:showsResponses="showsResponses" />
		<Submit
			v-else
			:form="form"
			publicView
			:shareHash="shareHash"
			:isLoggedIn="isLoggedIn"
			:readOnlyAnswers="readOnlyAnswers"
			:showsResponses="showsResponses"
			:summaryUrl="summaryUrl"
			:sidebarOpened="false" />
	</NcContent>
</template>

<script lang="ts">
import type { FormsForm, FormsShare } from './types/Entities.d.ts'

import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { defineComponent } from 'vue'
import { nextTick, onMounted, onUnmounted } from 'vue'
import NcContent from '@nextcloud/vue/components/NcContent'
import PublicSummary from './views/PublicSummary.vue'
import Submit from './views/Submit.vue'

const formsAppName = 'forms'

export default defineComponent({
	name: 'FormsSubmit',

	components: {
		NcContent,
		PublicSummary,
		Submit,
	},

	setup() {
		const form = loadState(formsAppName, 'form') as FormsForm
		const isLoggedIn = loadState(formsAppName, 'isLoggedIn') as boolean
		const isEmbedded = loadState(formsAppName, 'isEmbedded', false) as boolean
		const shareHash = loadState(formsAppName, 'shareHash') as string
		const readOnlyAnswers = {
			...loadState<FormsShare['readOnlyAnswers']>(
				formsAppName,
				'readOnlyAnswers',
				null,
			),
		}
		const isSummary = loadState(formsAppName, 'isSummary', false) as boolean
		const summaryUrl = loadState(formsAppName, 'summaryUrl', '') as string
		const formUrl = loadState(formsAppName, 'formUrl', '') as string
		const showsResponses = loadState(
			formsAppName,
			'showsResponses',
			false,
		) as boolean
		let resizeObserver: ResizeObserver | undefined

		const emitSubmitMessage = (id: number): void => {
			window.parent?.postMessage(
				{
					type: 'form-saved',
					payload: {
						id,
					},
				},
				'*',
			)
		}

		const onSubmitMessageEvent = (event: unknown): void => {
			const id = Number(event)
			if (Number.isFinite(id)) {
				emitSubmitMessage(id)
			}
		}

		/**
		 * @param target Target of which the size should be communicated
		 */
		const emitResizeMessage = (target: HTMLElement): void => {
			const rect = target.getBoundingClientRect()
			let height = rect.top + target.scrollHeight
			let width = target.scrollWidth

			// When submitted the height and width is 0
			if (height === 0) {
				target = document.querySelector(
					'.app-forms-embedded main .empty-content',
				) as HTMLElement
				height = target.getBoundingClientRect().top + target.scrollHeight
				width = Math.max(
					target.scrollWidth,
					(
						document.querySelector(
							'.app-forms-embedded main header',
						) as HTMLElement
					).scrollWidth,
				)
			}

			window.parent?.postMessage(
				{
					type: 'resize-iframe',
					payload: {
						width,
						height,
					},
				},
				'*',
			)
		}

		onMounted(() => {
			if (!isEmbedded) {
				return
			}

			document.getElementById('content')?.removeAttribute('role')
			subscribe('forms:last-updated:set', onSubmitMessageEvent)

			// Communicate window size to parent window in iframes
			resizeObserver = new ResizeObserver((entries) => {
				emitResizeMessage(entries[0].target as HTMLElement)
			})
			void nextTick(() => {
				const contentEl = document.querySelector(
					'.app-forms-embedded form, .app-forms-embedded .public-summary, .app-forms-embedded main .empty-content',
				)
				if (contentEl) {
					resizeObserver?.observe(contentEl)
				}
			})
		})

		onUnmounted(() => {
			unsubscribe('forms:last-updated:set', onSubmitMessageEvent)
			resizeObserver?.disconnect()
		})

		return {
			form,
			formUrl,
			isLoggedIn,
			isEmbedded,
			isSummary,
			readOnlyAnswers,
			shareHash,
			showsResponses,
			summaryUrl,
		}
	},
})
</script>

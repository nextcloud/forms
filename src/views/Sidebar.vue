<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcAppSidebar
		ref="sidebar"
		:open="sidebarOpened"
		:active="active"
		:name="sidebarTitle"
		@closed="returnFocus"
		@opened="sidebar?.focus()"
		@update:active="onUpdateActive"
		@update:open="$emit('update:sidebarOpened', $event)">
		<NcAppSidebarTab
			v-if="canEdit"
			id="forms-sharing"
			:order="0"
			:name="t('forms', 'Sharing')">
			<template #icon>
				<NcIconSvgWrapper
					:svg="
						active === 'forms-sharing'
							? IconPersonAddFill
							: IconPersonAdd
					" />
			</template>
			<SharingSidebarTab
				:form="sidebarForm"
				:locked="isSidebarLocked"
				:lockedUntil="lockedUntilFormatted"
				@update:formProp="onPropertyChange"
				@addShare="onAddShare"
				@removeShare="onRemoveShare"
				@updateShare="onUpdateShare" />
		</NcAppSidebarTab>

		<NcAppSidebarTab
			v-if="canEdit"
			id="forms-settings"
			:order="1"
			:name="t('forms', 'Settings')">
			<template #icon>
				<NcIconSvgWrapper
					:svg="
						active === 'forms-settings' ? IconSettingsFill : IconSettings
					" />
			</template>
			<SettingsSidebarTab
				:form="sidebarForm"
				:locked="isSidebarLocked"
				:lockedUntil="lockedUntilFormatted"
				@update:formProp="onPropertyChange" />
		</NcAppSidebarTab>

		<NcAppSidebarTab
			v-if="sidebarAllowComments"
			id="forms-comments"
			:order="2"
			:name="t('forms', 'Comments')">
			<template #icon>
				<NcIconSvgWrapper
					:svg="
						active === 'forms-comments' ? IconCommentFill : IconComment
					" />
			</template>
			<!-- Comments view will be mounted here by setupComments -->
			<div ref="commentsEl" class="forms-comments-root"></div>
		</NcAppSidebarTab>
	</NcAppSidebar>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm, FormsShare } from '../types/Entities.d.ts'

import { getCurrentUser } from '@nextcloud/auth'
import { emit as emitEvent } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { defineComponent } from 'vue'
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcAppSidebarTab from '@nextcloud/vue/components/NcAppSidebarTab'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import SettingsSidebarTab from '../components/SidebarTabs/SettingsSidebarTab.vue'
import SharingSidebarTab from '../components/SidebarTabs/SharingSidebarTab.vue'
import IconCommentFill from '../../img/symbols/comment-fill.svg?raw'
import IconComment from '../../img/symbols/comment.svg?raw'
import IconPersonAddFill from '../../img/symbols/person_add-fill.svg?raw'
import IconPersonAdd from '../../img/symbols/person_add.svg?raw'
import IconSettingsFill from '../../img/symbols/settings-fill.svg?raw'
import IconSettings from '../../img/symbols/settings.svg?raw'
import { useViewForm } from '../composables/useViewForm.ts'
import { PERMISSION_TYPES } from '../models/Permissions.ts'
import logger from '../utils/Logger.ts'
import { relativeDate } from '../utils/RelativeDate.ts'

interface CommentsViewLike {
	update: (id: number) => Promise<void> | void
	$mount: (el: Element) => void
}

type ShareWithId = FormsShare & { id: number }

export default defineComponent({
	// eslint-disable-next-line vue/multi-word-component-names
	name: 'Sidebar',

	components: {
		NcIconSvgWrapper,
		NcAppSidebar,
		NcAppSidebarTab,
		SharingSidebarTab,
		SettingsSidebarTab,
	},

	props: {
		active: {
			type: String,
			default: 'forms-sharing',
		},

		form: {
			type: Object as PropType<FormsForm>,
			required: true,
		},

		sidebarOpened: {
			type: Boolean,
			required: true,
		},
	},

	emits: ['update:sidebarOpened', 'update:active', 'update:form', 'open-sharing'],

	setup(props, { emit }) {
		const viewForm = useViewForm({ form: () => props.form, emit })
		const commentsEl = ref<Element | null>(null)
		const commentsView = ref<CommentsViewLike | null>(null)
		const localShares = ref<FormsShare[]>([...props.form.shares])
		const localFormOverrides = ref<Record<string, unknown>>({})
		const pendingChanges = new Map<
			string,
			{
				open: number
				last: symbol
				isRefused: boolean
				showsUnsavedText: boolean
				savedValue: unknown
			}
		>()
		const sidebar = ref<{
			$el: HTMLElement
			focus: () => void
		} | null>(null)
		let opener: HTMLElement | null = null

		watch(
			() => props.sidebarOpened,
			(opened) => {
				if (opened) {
					opener = document.activeElement as HTMLElement | null
				}
			},
		)

		/**
		 * Move the focus from the closed sidebar to the element that opened it, or to the button that opens the sidebar again if that element is gone
		 */
		const returnFocus = async (): Promise<void> => {
			const focused = document.activeElement
			if (focused !== document.body && !sidebar.value?.$el.contains(focused)) {
				return
			}
			await nextTick()
			if (opener !== document.body) {
				opener?.focus()
			}
			if (document.activeElement !== opener || opener === document.body) {
				sidebar.value?.focus()
			}
		}

		const canEdit = computed<boolean>(() =>
			props.form?.permissions?.includes(PERMISSION_TYPES.PERMISSION_EDIT),
		)

		const sidebarForm = computed<FormsForm>(() => ({
			...props.form,
			...localFormOverrides.value,
			shares: localShares.value,
		}))

		const sidebarAllowComments = computed<boolean>(() =>
			Boolean((sidebarForm.value as FormsForm).allowComments),
		)

		const isSidebarLocked = computed<boolean>(() => {
			const lockedUntil = (sidebarForm.value as FormsForm).lockedUntil
			const lockedBy = (sidebarForm.value as FormsForm).lockedBy
			return (
				lockedUntil === 0
				|| (Number(lockedUntil || 0) > moment().unix()
					&& lockedBy !== getCurrentUser()?.uid)
			)
		})

		const lockedUntilFormatted = computed<string>(() => {
			const lockedUntil = (sidebarForm.value as FormsForm).lockedUntil
			if (!lockedUntil) {
				return ''
			}
			return relativeDate(lockedUntil)
		})

		const sidebarTitle = computed<string>(() =>
			props.active === 'forms-comments'
				? t('forms', 'Form comments')
				: t('forms', 'Form settings'),
		)

		const onUpdateActive = (active: string): void => {
			emit('update:active', active)
		}

		// Mount or update the Comments view inside the sidebar
		const setupComments = async (): Promise<void> => {
			// comments disabled for this form
			if (!(sidebarForm.value as FormsForm).allowComments) {
				return
			}

			// comments element missing
			const el = commentsEl.value
			if (!el) {
				logger.debug('setupComments: no comments element found')
				return
			}

			if (!commentsView.value) {
				const commentsCtor = (
					window as unknown as {
						OCA?: {
							Comments?: {
								View?: new (
									scope: string,
									options: { propsData: { resourceId: number } },
								) => CommentsViewLike
							}
						}
					}
				).OCA?.Comments?.View

				if (!commentsCtor) {
					logger.debug('setupComments: comments constructor not available')
					return
				}

				commentsView.value = new commentsCtor('forms', {
					propsData: { resourceId: (sidebarForm.value as FormsForm).id },
				})
			}
			await commentsView.value.update((sidebarForm.value as FormsForm).id)
			commentsView.value.$mount(el)
		}

		const teardownComments = (): void => {
			commentsView.value = null
		}

		/**
		 * Show a value of a property of the form
		 *
		 * @param property The name of the property
		 * @param value The value
		 */
		const showProperty = (property: string, value: unknown): void => {
			localFormOverrides.value = {
				...localFormOverrides.value,
				[property]: value,
			}

			emit('update:form', {
				...props.form,
				...localFormOverrides.value,
				shares: localShares.value,
			})
		}

		/**
		 * Save Form-Properties. When the last change of a property could not be saved, its last saved value is shown
		 * again once all open changes are answered. A typed text stays for another try.
		 *
		 * @param property The Name of the Property to update
		 * @param newVal The new Property value
		 */
		const onPropertyChange = async (
			property: string,
			newVal: unknown,
		): Promise<void> => {
			const id = Symbol(property)
			const pending = pendingChanges.get(property) ?? {
				open: 0,
				last: id,
				isRefused: false,
				showsUnsavedText: false,
				savedValue: sidebarForm.value[property as keyof FormsForm],
			}
			pending.open++
			pending.last = id
			pendingChanges.set(property, pending)
			showProperty(property, newVal)

			const isSaved = await viewForm.saveFormPropertyValue(property, newVal)
			if (pendingChanges.get(property) !== pending) {
				return
			}
			if (isSaved) {
				pending.savedValue = newVal
			}
			if (pending.last === id) {
				const isTypedText = typeof newVal === 'string' && newVal !== ''
				pending.isRefused = !isSaved && !isTypedText
				pending.showsUnsavedText = !isSaved && isTypedText
			}
			pending.open--
			if (pending.open > 0) {
				return
			}
			if (!pending.showsUnsavedText) {
				pendingChanges.delete(property)
			}
			if (pending.isRefused) {
				showProperty(property, pending.savedValue)
			}
		}

		/**
		 * Adding/Removing Share from the reactive object. API-Request is done in sharing-tab.
		 *
		 * @param share The respective share object
		 */
		const onAddShare = (share: FormsShare): void => {
			const newShares = [...localShares.value, share]
			localShares.value = newShares
			emit('update:form', { ...props.form, shares: newShares })
			emitEvent('forms:last-updated:set', props.form.id)
		}

		const onRemoveShare = (share: ShareWithId): void => {
			const newShares = localShares.value.filter(
				(search): boolean =>
					!('id' in (search as unknown as Record<string, unknown>))
					|| (search as ShareWithId).id !== share.id,
			)
			localShares.value = newShares
			emit('update:form', { ...props.form, shares: newShares })
			emitEvent('forms:last-updated:set', props.form.id)
		}

		/**
		 * Show changed properties of a share. API-Request is done in sharing-tab.
		 *
		 * @param share The id of the share and its changed properties
		 */
		const onUpdateShare = (
			share: Pick<ShareWithId, 'id'> & Partial<FormsShare>,
		): void => {
			const newShares = localShares.value.map((currentShare) =>
				'id' in (currentShare as unknown as Record<string, unknown>)
				&& (currentShare as ShareWithId).id === share.id
					? { ...currentShare, ...share }
					: currentShare,
			)
			localShares.value = newShares
			emit('update:form', { ...props.form, shares: newShares })
		}

		watch(
			() => props.form,
			(nextForm) => {
				const nextOverrides = Object.fromEntries(
					Object.entries(localFormOverrides.value).filter(
						([key, value]) =>
							(nextForm as unknown as Record<string, unknown>)[key]
							!== value,
					),
				)
				localFormOverrides.value = nextOverrides
			},
		)

		watch(
			() => props.form.shares,
			(shares) => {
				localShares.value = [...shares]
			},
		)

		watch(
			() => props.form.id,
			(newId) => {
				localShares.value = [...props.form.shares]
				localFormOverrides.value = {}
				pendingChanges.clear()

				// Only update comments when the Comments tab is active
				if (props.active !== 'forms-comments') {
					return
				}

				// Only update comments when commentsView is instantiated, else setup commentsView
				if (commentsView.value) {
					void commentsView.value.update(newId)
				} else {
					void setupComments()
				}
			},
		)

		watch(
			() => props.active,
			(active) => {
				if (active === 'forms-comments') {
					void setupComments()
				} else {
					teardownComments()
				}
			},
		)

		onMounted(() => {
			void nextTick(() => {
				if (props.active === 'forms-comments') {
					void setupComments()
				}

				// If the user cannot edit, prefer the comments tab when available
				// Use the mounted comments element as the availability check rather than
				// consulting `form.allowComments` (the tab is rendered with v-if).
				if (
					!canEdit.value
					&& commentsEl.value
					&& props.active !== 'forms-comments'
				) {
					onUpdateActive('forms-comments')
				}
			})
		})

		onUnmounted(teardownComments)

		return {
			...viewForm,
			t,
			IconComment,
			IconCommentFill,
			IconSettings,
			IconSettingsFill,
			IconPersonAdd,
			IconPersonAddFill,
			commentsEl,
			sidebar,
			returnFocus,
			canEdit,
			sidebarForm,
			sidebarAllowComments,
			isSidebarLocked,
			lockedUntilFormatted,
			sidebarTitle,
			onUpdateActive,
			onPropertyChange,
			onAddShare,
			onRemoveShare,
			onUpdateShare,
		}
	},
})
</script>

<style lang="scss" scoped>
.app-sidebar__tab:focus {
	box-shadow: none;
}

h3 {
	font-weight: bold;
	margin-inline-start: 8px;
	margin-block-end: 8px;
}

@media only screen and (max-width: 512px) {
	aside.app-sidebar {
		--app-sidebar-width: 100%;
	}
}
</style>

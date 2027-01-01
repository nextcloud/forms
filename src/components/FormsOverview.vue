<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="forms-overview">
		<section v-if="canCreateForms" class="forms-overview__templates">
			<div class="forms-overview__title">
				<h2 :id="templatesHeadingId" class="forms-overview__heading">
					{{ t('forms', 'Create a new form') }}
				</h2>
				<div v-if="hideTemplates" class="forms-overview__actions">
					<NcButton
						:aria-busy="loadingTemplates"
						variant="primary"
						@click="$emit('newForm')">
						<template #icon>
							<NcLoadingIcon v-if="loadingTemplates" />
							<NcIconSvgWrapper v-else :svg="FormsAddIcon" />
						</template>
						{{ t('forms', 'New form') }}
					</NcButton>
					<NcButton variant="secondary" @click="$emit('importForm')">
						<template #icon>
							<NcIconSvgWrapper :svg="IconUpload" />
						</template>
						{{ t('forms', 'Import form') }}
					</NcButton>
				</div>
				<NcButton
					v-if="templates?.length || hideTemplates || reopened"
					:alignment="isMobile ? 'center' : 'center-reverse'"
					:aria-label="hideTemplatesLabel"
					:title="isMobile ? hideTemplatesLabel : undefined"
					class="forms-overview__toggle"
					variant="tertiary"
					@click="onToggleTemplates">
					<template #icon>
						<NcIconSvgWrapper
							:svg="hideTemplates ? IconArrowDown : IconArrowUp" />
					</template>
					<template v-if="!isMobile" #default>
						{{ hideTemplatesLabel }}
					</template>
				</NcButton>
			</div>
			<TemplateCards
				v-if="!hideTemplates"
				:aria-labelledby="templatesHeadingId"
				:loading="loadingTemplates"
				row
				:templates="templates"
				@choose="$emit('newForm', $event)"
				@import="$emit('importForm')"
				@showAll="$emit('newForm')" />
		</section>

		<div class="forms-overview__recent">
			<div class="forms-overview__switch">
				<PillMenu
					:active="lists[showResponses ? 1 : 0]"
					:groupLabel="t('forms', 'Overview')"
					:options="lists"
					@update:active="$router.push({ name: String($event.id) })" />
				<GridViewToggle v-if="!showResponses" />
			</div>
			<RecentResponsesList v-if="showResponses" :forms="activeForms" />
			<FormsList
				v-else
				hideTitle
				:name="t('forms', 'Recent forms')"
				:forms="forms"
				:columns="[
					{ key: 'sharing', name: t('forms', 'Sharing') },
					{ key: 'responses', name: t('forms', 'Responses') },
					{ key: 'date', name: t('forms', 'Modified') },
				]"
				:emptyName="t('forms', 'No recent forms')"
				:emptyIcon="FormsIcon">
				<template #default="{ form }">
					<AppNavigationForm
						:form="form"
						:grid="gridView"
						showDetails
						thumbnail
						sharingColumn
						:readOnly="!ownFormIds.has(form.id)"
						:sharedIndicator="gridView && !ownFormIds.has(form.id)"
						:unlisted="unlistedFormIds.has(form.id)"
						forceDisplayActions
						@archiveToggled="$emit('archiveToggled', $event)"
						@openSharing="$emit('openSharing', $event)"
						@clone="$emit('clone', $event)"
						@delete="
							(id, permanent, item) =>
								$emit('delete', id, permanent, item)
						" />
				</template>
			</FormsList>
		</div>
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm, FormsTemplate } from '../types/Entities.d.ts'

import { t } from '@nextcloud/l10n'
import { useIsSmallMobile } from '@nextcloud/vue'
import { computed, defineComponent, ref, useId, watch } from 'vue'
import { useRoute } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import AppNavigationForm from './AppNavigationForm.vue'
import FormsList from './FormsList.vue'
import GridViewToggle from './GridViewToggle.vue'
import PillMenu from './PillMenu.vue'
import RecentResponsesList from './RecentResponsesList.vue'
import TemplateCards from './TemplateCards.vue'
import FormsIcon from '../../img/forms-dark.svg?raw'
import FormsAddIcon from '../../img/forms_add.svg?raw'
import IconArrowDown from '../../img/symbols/keyboard_arrow_down.svg?raw'
import IconArrowUp from '../../img/symbols/keyboard_arrow_up.svg?raw'
import IconUpload from '../../img/symbols/upload.svg?raw'
import { gridView } from '../composables/useGridView.ts'
import {
	hideTemplates,
	toggleHideTemplates,
} from '../composables/useHideTemplates.ts'

/**
 * The start page of the app: cards to create a new form and the recent forms or responses
 */
export default defineComponent({
	name: 'FormsOverview',

	components: {
		AppNavigationForm,
		FormsList,
		GridViewToggle,
		NcButton,
		NcIconSvgWrapper,
		NcLoadingIcon,
		PillMenu,
		RecentResponsesList,
		TemplateCards,
	},

	props: {
		/** The recent forms, own and shared ones */
		forms: {
			type: Array as PropType<FormsForm[]>,
			required: true,
		},

		/** All forms the user has access to that are not archived or in the trash, by their id */
		activeForms: {
			type: Object as PropType<Map<number, FormsForm>>,
			required: true,
		},

		/** Ids of the forms the user owns */
		ownFormIds: {
			type: Object as PropType<Set<number>>,
			required: true,
		},

		/** Ids of the forms opened by their link that the navigation does not list */
		unlistedFormIds: {
			type: Object as PropType<Set<number>>,
			required: true,
		},

		/** The templates to offer, null until they are loaded, which waits while they are hidden */
		templates: {
			type: Array as PropType<FormsTemplate[] | null>,
			default: null,
		},

		canCreateForms: {
			type: Boolean,
			required: true,
		},

		/** Whether all templates are being loaded for a new form */
		loadingTemplates: {
			type: Boolean,
			required: true,
		},
	},

	emits: {
		archiveToggled: (item?: Element) =>
			item === undefined || item instanceof Element,

		/**
		 * Create a form
		 *
		 * @param choice The template or 'blank', undefined to let the user choose.
		 */
		newForm: (choice?: FormsTemplate | 'blank') =>
			choice === undefined || choice === 'blank' || typeof choice === 'object',

		importForm: () => true,
		openSharing: (hash: string) => typeof hash === 'string',
		clone: (id: number) => typeof id === 'number',
		delete: (id: number, permanent?: boolean, item?: Element) =>
			typeof id === 'number'
			&& (permanent === undefined || typeof permanent === 'boolean')
			&& (item === undefined || item instanceof Element),
	},

	setup(props) {
		/** Whether the user showed the templates again, which keeps the button while they load */
		const reopened = ref(false)
		const onToggleTemplates = (): void => {
			reopened.value = hideTemplates.value
			void toggleHideTemplates()
		}
		watch(
			() => props.templates,
			() => {
				reopened.value = false
			},
		)

		const route = useRoute()

		return {
			lists: [
				{ id: 'root', title: t('forms', 'Recent forms') },
				{ id: 'responses', title: t('forms', 'Recent responses') },
			],

			showResponses: computed(() => route.name === 'responses'),
			templatesHeadingId: useId(),
			gridView,
			hideTemplates,
			hideTemplatesLabel: computed(() =>
				hideTemplates.value
					? t('forms', 'Show templates')
					: t('forms', 'Hide templates'),
			),

			isMobile: useIsSmallMobile(),
			onToggleTemplates,
			reopened,
			FormsAddIcon,
			FormsIcon,
			IconArrowDown,
			IconArrowUp,
			IconUpload,
			t,
		}
	},
})
</script>

<style scoped lang="scss">
.forms-overview {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	min-height: 100%;
	padding-block: var(--app-navigation-padding);
	padding-inline: calc(var(--default-grid-baseline) * 4);

	&__templates {
		container-type: inline-size;
	}

	&__title {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 4);
	}

	&__actions {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__toggle {
		margin-inline-start: auto;
	}

	&__heading {
		margin-block: 0;
		margin-inline-start: 0;
		font-size: 18px;
		line-height: var(--default-clickable-area);
	}

	> :first-child .forms-overview__heading {
		margin-inline-start: calc(
			var(--default-clickable-area) +
				var(--app-navigation-padding) - var(--default-grid-baseline) * 4
		);
	}

	&__recent {
		display: flex;
		flex: 1;
		flex-direction: column;
		min-height: 0;
	}

	&__switch {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--default-grid-baseline);
	}

	> :first-child .forms-overview__switch {
		margin-inline-start: calc(
			var(--default-clickable-area) +
				var(--app-navigation-padding) - var(--default-grid-baseline) * 3
		);
	}

	.pill-menu {
		@media (max-width: 768px) {
			flex: 1;
		}

		@media (min-width: 769px) {
			white-space: nowrap;
		}
	}

	.forms-list {
		flex: 1;
		min-height: 0;
		padding: 0;
	}
}
</style>

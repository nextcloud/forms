<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcContent appName="forms">
		<NcAppContent class="forms-emptycontent">
			<NcEmptyContent
				:name="currentModel.title"
				:description="currentModel.description">
				<template #icon>
					<NcIconSvgWrapper :svg="currentModel.icon" :size="64" />
				</template>
				<template v-if="summaryUrl" #action>
					<SeeResultsButton :href="summaryUrl" />
				</template>
				<template v-else-if="renderAs === 'trashed'" #action>
					<NcButton :href="formUrl" variant="primary">
						{{ t('forms', 'Open in Forms') }}
					</NcButton>
				</template>
			</NcEmptyContent>
		</NcAppContent>
	</NcContent>
</template>

<script lang="ts">
import { loadState } from '@nextcloud/initial-state'
import { getCanonicalLocale, t } from '@nextcloud/l10n'
import { computed, defineComponent } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import SeeResultsButton from './components/SeeResultsButton.vue'
import FormsIcon from '../img/forms-dark.svg?raw'
import IconCheck from '../img/symbols/check.svg?raw'
import IconDelete from '../img/symbols/delete.svg?raw'
import IconLink from '../img/symbols/link.svg?raw'
import IconSchedule from '../img/symbols/schedule.svg?raw'

const formsAppName = 'forms'

/**
 * !! Keep Model-Names in sync with Constants EMTPY_... in lib/Constants.php !!
 * Models for each EmptyContent rendering taking resp. title and subtitle
 */
const renderModels: Record<
	string,
	{ title: string; description: string; icon: string }
> = {
	notfound: {
		title: t('forms', 'Form not found'),
		description: t('forms', 'This form does not exist'),
		icon: FormsIcon,
	},

	expired: {
		title: t('forms', 'Form expired'),
		description: t(
			'forms',
			'This form has expired and is no longer taking responses',
		),
		icon: IconCheck,
	},

	notyetopen: {
		title: t('forms', 'Form not yet open'),
		description: '',
		icon: IconSchedule,
	},

	trashed: {
		title: t('forms', 'Form in the trash'),
		description: '',
		icon: IconDelete,
	},

	unavailable: {
		title: t('forms', 'Form not available through this link'),
		description: t(
			'forms',
			'The form has changed and this link takes no more responses. Ask the person who sent it to you for a new one.',
		),
		icon: IconLink,
	},
}

export default defineComponent({
	name: 'FormsEmptyContent',

	components: {
		NcAppContent,
		NcButton,
		NcContent,
		NcEmptyContent,
		NcIconSvgWrapper,
		SeeResultsButton,
	},

	setup() {
		const renderAs = loadState(formsAppName, 'renderAs') as string
		const summaryUrl = loadState(formsAppName, 'summaryUrl', '') as string
		const formUrl = loadState(formsAppName, 'formUrl', '') as string
		const currentModel = computed(() => {
			if (renderAs === 'notyetopen') {
				const opens = loadState(formsAppName, 'opens', 0) as number
				const date = new Date(opens * 1000).toLocaleString(
					getCanonicalLocale(),
					{ dateStyle: 'long', timeStyle: 'short' },
				)
				return {
					...renderModels.notyetopen,
					description: t(
						'forms',
						'This form will open on {date}',
						{ date },
						{ escape: false, sanitize: false },
					),
				}
			}
			if (renderAs === 'trashed') {
				const deletedPermanentlyAfter = loadState<number>(
					formsAppName,
					'deletedPermanentlyAfter',
					0,
				)
				const date = new Date(
					deletedPermanentlyAfter * 1000,
				).toLocaleDateString(getCanonicalLocale(), { dateStyle: 'long' })
				return {
					...renderModels.trashed,
					description: t(
						'forms',
						'This form is in the trash and does not take responses. It will be deleted permanently on {date}.',
						{ date },
						{ escape: false, sanitize: false },
					),
				}
			}
			return renderModels[renderAs]
		})

		return {
			currentModel,
			formUrl,
			renderAs,
			summaryUrl,
			t,
		}
	},
})
</script>

<style lang="scss" scoped>
.forms-emptycontent {
	flex-basis: 100vw;
	flex-direction: column;
	height: 100%;
	display: flex;
}
</style>

<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="result-webhook">
		<NcCheckboxRadioSwitch
			:modelValue="enabled"
			:disabled="disabled"
			aria-describedby="forms-settings__result-webhook"
			type="switch"
			@update:modelValue="onEnabledChange">
			<!-- TRANSLATORS A URL that receives each response and answers with a message shown to the respondent -->
			{{ t('forms', 'Result webhook') }}
		</NcCheckboxRadioSwitch>
		<p id="forms-settings__result-webhook" class="settings-hint">
			{{
				t(
					'forms',
					'After each response, send the answers to a URL and show the Markdown it returns to the respondent.',
				)
			}}
		</p>
		<div v-show="enabled" class="settings-div--indent result-webhook__fields">
			<NcTextField
				v-model="url"
				type="url"
				:label="t('forms', 'Webhook URL')"
				placeholder="https://"
				:disabled="disabled || saving"
				:error="!!urlError"
				:helperText="urlError"
				@change="saveUrl" />
			<NcNoteCard
				v-if="isUnencrypted"
				type="warning"
				:text="
					t(
						'forms',
						'The answers are sent unencrypted over http. Use https unless the webhook runs inside your own network.',
					)
				" />
			<NcNoteCard
				v-if="secretRemovedNotice"
				type="info"
				:text="
					t(
						'forms',
						'The secret was removed because the webhook moved to another host. Set a new secret for it.',
					)
				" />

			<template v-if="secretSet && !replacingSecret">
				<p class="result-webhook__secret-set">
					{{
						t(
							'forms',
							'A secret is set. Requests are signed in the X-Nextcloud-Forms-Signature header.',
						)
					}}
				</p>
				<div class="result-webhook__buttons">
					<NcButton
						:disabled="disabled || saving"
						variant="secondary"
						@click="replacingSecret = true">
						{{ t('forms', 'Replace secret') }}
					</NcButton>
					<NcButton
						:disabled="disabled || saving"
						variant="tertiary"
						@click="saveSecret('')">
						{{ t('forms', 'Remove secret') }}
					</NcButton>
				</div>
			</template>
			<NcPasswordField
				v-else
				v-model="secret"
				:label="t('forms', 'Secret (optional)')"
				:helperText="
					secretError
					|| t(
						'forms',
						'Used to sign requests with HMAC-SHA256. It cannot be shown again after saving.',
					)
				"
				:error="!!secretError"
				:maxlength="255"
				:disabled="disabled || saving"
				autocomplete="new-password"
				@change="saveSecret(secret)" />

			<NcButton
				:disabled="disabled || saving || testing || !savedUrl"
				variant="secondary"
				wide
				@click="sendTestRequest">
				<template v-if="testing" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				<!-- TRANSLATORS Sends dummy answers to the result webhook to check that it works -->
				{{ t('forms', 'Send test request') }}
			</NcButton>
			<NcNoteCard
				v-if="testError"
				type="error"
				:heading="t('forms', 'Test request failed')"
				:text="testError" />
			<NcNoteCard v-else-if="testStatus" type="success" :heading="testHeading">
				<!-- eslint-disable vue/no-v-html -->
				<div
					v-if="testResultHTML"
					class="result-webhook__test-result"
					v-html="testResultHTML" />
				<p v-else>
					{{ testNoMessageHint }}
				</p>
				<!-- eslint-enable vue/no-v-html -->
			</NcNoteCard>
		</div>
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm } from '../../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, inject, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import logger from '../../utils/Logger.ts'

interface MarkdownRenderer {
	render: (input: string) => string
}

/**
 * The OCS error message of a failed request, if any
 *
 * @param error The axios error
 */
function ocsErrorMessage(error: unknown): string {
	const message = (
		error as { response?: { data?: { ocs?: { meta?: { message?: string } } } } }
	).response?.data?.ocs?.meta?.message
	return message || t('forms', 'Error while saving form')
}

export default defineComponent({
	name: 'ResultWebhookSettings',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcPasswordField,
		NcTextField,
	},

	props: {
		form: {
			type: Object as PropType<FormsForm>,
			required: true,
		},

		disabled: {
			type: Boolean,
			default: false,
		},
	},

	// Emitted after the value was stored, so the form can be updated without saving again
	emits: ['saved'],

	setup(props, { emit }) {
		const markdownit = inject<MarkdownRenderer | null>('$markdownit', null)

		const savedUrl = ref(props.form.resultWebhookUrl ?? '')
		const url = ref(savedUrl.value)
		const secretSet = ref(props.form.resultWebhookSecretSet ?? false)
		const secret = ref('')
		const replacingSecret = ref(false)
		const secretRemovedNotice = ref(false)
		const switchedOn = ref(false)
		const saving = ref(false)
		const testing = ref(false)
		const urlError = ref('')
		const secretError = ref('')
		const testError = ref('')
		const testResult = ref('')
		const testStatus = ref<'processed' | 'started' | null>(null)
		const testNoMessageHint = computed(() =>
			testStatus.value === 'started'
				? t(
						'forms',
						'It sent no message, so respondents see "Your response is being processed."',
					)
				: t(
						'forms',
						'It sent no message, so respondents see "Your response was processed."',
					),
		)
		const testHeading = computed(() =>
			testStatus.value === 'started'
				? t('forms', 'The webhook started processing (HTTP 202).')
				: t('forms', 'The webhook processed the request.'),
		)

		watch(
			() => props.form.id,
			() => {
				savedUrl.value = props.form.resultWebhookUrl ?? ''
				url.value = savedUrl.value
				secretSet.value = props.form.resultWebhookSecretSet ?? false
				secret.value = ''
				replacingSecret.value = false
				secretRemovedNotice.value = false
				switchedOn.value = false
				urlError.value = ''
				secretError.value = ''
				testError.value = ''
				testResult.value = ''
				testStatus.value = null
			},
		)

		const enabled = computed(() => switchedOn.value || savedUrl.value !== '')
		const isUnencrypted = computed(() =>
			savedUrl.value.toLowerCase().startsWith('http://'),
		)

		/**
		 * Host of a URL, or null if it cannot be parsed
		 *
		 * @param value The URL
		 */
		const hostOf = (value: string): string | null => {
			try {
				return new URL(value).hostname.toLowerCase()
			} catch {
				return null
			}
		}

		const testResultHTML = computed(() => {
			if (!testResult.value) {
				return ''
			}
			return markdownit ? markdownit.render(testResult.value) : ''
		})

		const patch = async (
			keyValuePairs: Record<string, string>,
		): Promise<void> => {
			await axios.patch(
				generateOcsUrl('apps/forms/api/v3/forms/{id}', {
					id: props.form.id,
				}),
				{ keyValuePairs },
			)
		}

		const saveUrl = async (): Promise<void> => {
			const newUrl = url.value.trim()
			if (newUrl === savedUrl.value) {
				urlError.value = ''
				return
			}
			saving.value = true
			try {
				await patch({ resultWebhookUrl: newUrl })
				// The server removes the secret when the webhook moves to another host
				if (secretSet.value && hostOf(newUrl) !== hostOf(savedUrl.value)) {
					secretSet.value = false
					replacingSecret.value = false
					secretRemovedNotice.value = newUrl !== ''
					emit('saved', 'resultWebhookSecretSet', false)
				}
				savedUrl.value = newUrl
				url.value = newUrl
				urlError.value = ''
				testError.value = ''
				testResult.value = ''
				testStatus.value = null
				emit('saved', 'resultWebhookUrl', newUrl === '' ? null : newUrl)
			} catch (error) {
				logger.error('Error while saving the result webhook URL', { error })
				urlError.value = ocsErrorMessage(error)
			} finally {
				saving.value = false
			}
		}

		const saveSecret = async (newSecret: string): Promise<void> => {
			if (newSecret === '' && !secretSet.value) {
				return
			}
			saving.value = true
			try {
				await patch({ resultWebhookSecret: newSecret })
				secretSet.value = newSecret !== ''
				secretRemovedNotice.value = false
				secret.value = ''
				replacingSecret.value = false
				secretError.value = ''
				emit('saved', 'resultWebhookSecretSet', secretSet.value)
			} catch (error) {
				logger.error('Error while saving the result webhook secret', {
					error,
				})
				secretError.value = ocsErrorMessage(error)
			} finally {
				saving.value = false
			}
		}

		const onEnabledChange = async (checked: boolean): Promise<void> => {
			switchedOn.value = checked
			if (checked) {
				return
			}
			url.value = ''
			await saveUrl()
			await saveSecret('')
		}

		const sendTestRequest = async (): Promise<void> => {
			testing.value = true
			testError.value = ''
			testResult.value = ''
			testStatus.value = null
			try {
				const response = await axios.post(
					generateOcsUrl(
						'apps/forms/api/v3/forms/{id}/result-webhook/test',
						{
							id: props.form.id,
						},
					),
				)
				const { resultStatus, resultMessage } = response.data.ocs.data
				testStatus.value =
					resultStatus === 'started' ? 'started' : 'processed'
				testResult.value = resultMessage ?? ''
			} catch (error) {
				logger.error('Result webhook test request failed', { error })
				testError.value = ocsErrorMessage(error)
			} finally {
				testing.value = false
			}
		}

		return {
			t,
			url,
			savedUrl,
			secret,
			secretSet,
			replacingSecret,
			enabled,
			isUnencrypted,
			secretRemovedNotice,
			saving,
			testing,
			urlError,
			secretError,
			testError,
			testResultHTML,
			testStatus,
			testHeading,
			testNoMessageHint,
			saveUrl,
			saveSecret,
			onEnabledChange,
			sendTestRequest,
		}
	},
})
</script>

<style lang="scss" scoped>
@use '../../scssmixins/markdownOutput.scss' as *;

.settings-div--indent {
	margin-inline-start: 40px;
}

.settings-hint {
	color: var(--color-text-maxcontrast);
	padding-inline-start: 16px;
}

.result-webhook {
	&__fields {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__secret-set {
		color: var(--color-text-maxcontrast);
	}

	&__buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--default-grid-baseline);
	}

	&__test-result {
		@include markdown-output;
	}
}
</style>

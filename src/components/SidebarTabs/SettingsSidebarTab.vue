<!--
  - SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="sidebar-tabs__content">
		<div v-if="locked">
			<NcNoteCard
				type="info"
				:heading="t('forms', 'Form is locked')"
				:text="
					t('forms', 'Lock by {lockedBy}, expires: {lockedUntil}', {
						lockedBy: form.lockedBy ? form.lockedBy : form.ownerId,
						lockedUntil:
							lockedUntil === '' ? t('forms', 'never') : lockedUntil,
					})
				" />
			<NcButton
				v-if="isCurrentUserOwner"
				wide
				@click="onFormLockChange(false)">
				<template #icon>
					<NcIconSvgWrapper :svg="svgLockOpen" />
				</template>
				<!-- TRANSLATORS text for the action triggered by the button -->
				{{ t('forms', 'Unlock form') }}
			</NcButton>
		</div>

		<NcFormGroup :label="t('forms', 'Availability')">
			<PillMenu
				:active="activeStateOption"
				:groupLabel="t('forms', 'Form status')"
				:options="stateOptions"
				@update:active="onFormStateChange" />
			<p class="settings-hint">
				{{ t('forms', 'Closed forms do not accept new responses.') }}
				{{
					t(
						'forms',
						'Archived forms do not accept new responses and cannot be modified.',
					)
				}}
			</p>
			<NcFormBox>
				<NcFormBoxSwitch
					:modelValue="formOpens"
					:label="t('forms', 'Set opening date')"
					:description="
						!formOpens && !canSetOpeningDate && !formArchived
							? t(
									'forms',
									'The form expires too soon to set an opening date.',
								)
							: undefined
					"
					:disabled="
						formArchived || locked || (!formOpens && !canSetOpeningDate)
					"
					@update:modelValue="onFormOpensChange" />
			</NcFormBox>
			<div v-show="formOpens && !formArchived" class="settings-div--indent">
				<NcInputField
					v-if="!locked"
					id="opensDatetimePicker"
					v-model="dateDrafts.opens"
					:label="t('forms', 'Opening date')"
					:min="toInputValue(isOpened ? openingDate : openingDateMin)"
					:max="toInputValue(openingDateMax)"
					:error="!!dateErrors.opens"
					:helperText="
						dateErrors.opens || stringifyOpeningDate(openingDate)
					"
					type="datetime-local"
					@keydown.enter="saveDate('opens')"
					@focusout="saveDate('opens')" />
				<p v-else>
					{{ stringifyOpeningDate(openingDate) }}
				</p>
			</div>
			<NcFormBox>
				<NcFormBoxSwitch
					:modelValue="formExpires"
					:label="t('forms', 'Set expiration date')"
					:disabled="formArchived || locked"
					@update:modelValue="onFormExpiresChange" />
			</NcFormBox>
			<div v-show="formExpires && !formArchived" class="settings-div--indent">
				<NcInputField
					v-if="!locked"
					id="expiresDatetimePicker"
					v-model="dateDrafts.expires"
					:label="t('forms', 'Expiration date')"
					:min="
						toInputValue(isExpired ? expirationDate : expirationDateMin)
					"
					:max="toInputValue(expirationDateMax)"
					:error="!!dateErrors.expires"
					:helperText="dateErrors.expires || stringifyDate(expirationDate)"
					type="datetime-local"
					@keydown.enter="saveDate('expires')"
					@focusout="saveDate('expires')" />
				<p v-else>
					{{ stringifyDate(expirationDate) }}
				</p>
				<NcCheckboxRadioSwitch
					:modelValue="form.showExpiration"
					:disabled="locked"
					type="switch"
					@update:modelValue="onShowExpirationChange">
					{{ t('forms', 'Show expiration date on form') }}
				</NcCheckboxRadioSwitch>
			</div>
			<NcFormBox>
				<NcFormBoxSwitch
					:modelValue="hasMaxSubmissions"
					:label="t('forms', 'Limit number of responses')"
					:disabled="formArchived || locked"
					@update:modelValue="onMaxSubmissionsChange" />
			</NcFormBox>
			<div
				v-show="hasMaxSubmissions && !formArchived"
				class="settings-div--indent">
				<NcInputField
					v-model="maxSubmissionsInput"
					type="number"
					:min="1"
					:max="maxInteger"
					:disabled="locked"
					:aria-invalid="maxSubmissionsValid ? undefined : 'true'"
					:error="!maxSubmissionsValid"
					:helperText="maxSubmissionsHelp"
					:label="t('forms', 'Maximum number of responses')"
					@update:modelValue="onMaxSubmissionsValueChange" />
				<p class="settings-hint">
					{{
						t(
							'forms',
							'Form will be closed automatically when the limit is reached.',
						)
					}}
				</p>
			</div>
		</NcFormGroup>

		<NcFormGroup :label="t('forms', 'Responses')">
			<NcFormBox>
				<NcFormBoxSwitch
					:modelValue="form.isAnonymous"
					:label="t('forms', 'Store responses anonymously')"
					:disabled="formArchived || locked"
					@update:modelValue="onAnonChange" />
				<NcFormBoxSwitch
					:modelValue="submitMultiple"
					:label="t('forms', 'Allow multiple responses per person')"
					:description="disableSubmitMultipleExplanation || undefined"
					:disabled="disableSubmitMultiple || formArchived || locked"
					@update:modelValue="onSubmitMultipleChange" />
				<NcFormBoxSwitch
					:modelValue="form.allowEditSubmissions"
					:label="t('forms', 'Allow editing own responses')"
					:disabled="formArchived || locked"
					@update:modelValue="onAllowEditSubmissionsChange" />
				<NcFormBoxSwitch
					:modelValue="form.shuffleQuestions"
					:label="t('forms', 'Shuffle question order')"
					:description="shuffleQuestionsHint"
					:disabled="formArchived || locked"
					@update:modelValue="onShuffleQuestionsChange" />
			</NcFormBox>
			<NcNoteCard v-if="shuffleJumpWarning" type="warning">
				{{ shuffleJumpWarning }}
			</NcNoteCard>
		</NcFormGroup>

		<NcFormGroup v-if="hasPages" :label="t('forms', 'Presentation')">
			<NcFormBox>
				<NcFormBoxSwitch
					:modelValue="form.showProgressBar"
					:label="t('forms', 'Show progress bar')"
					:disabled="formArchived || locked"
					@update:modelValue="onShowProgressBarChange" />
			</NcFormBox>
		</NcFormGroup>

		<NcFormGroup v-if="appConfig.allowComments" :label="t('forms', 'Comments')">
			<NcFormBox>
				<NcFormBoxSwitch
					:modelValue="form.allowComments"
					:label="t('forms', 'Allow comments')"
					:disabled="formArchived || locked"
					@update:modelValue="onAllowCommentsChange" />
			</NcFormBox>
		</NcFormGroup>

		<NcFormGroup :label="t('forms', 'After submission')">
			<NcFormBox>
				<NcFormBoxSwitch
					:modelValue="hasCustomSubmissionMessage"
					:label="t('forms', 'Custom submission message')"
					:disabled="formArchived || locked"
					@update:modelValue="onUpdateHasCustomSubmissionMessage" />
			</NcFormBox>
			<div
				v-show="hasCustomSubmissionMessage"
				class="settings-div--indent submission-message">
				<textarea
					v-if="!formArchived && (editMessage || !form.submissionMessage)"
					ref="submissionMessageInput"
					v-click-outside="
						() => {
							editMessage = false
						}
					"
					aria-describedby="forms-submission-message-description"
					:aria-label="t('forms', 'Custom submission message')"
					:value="form.submissionMessage"
					:disabled="locked"
					:maxlength="maxStringLengths.submissionMessage"
					:placeholder="
						t(
							'forms',
							'Message to show after a user submitted the form (formatting using Markdown is supported)',
						)
					"
					class="submission-message__input"
					@blur="editMessage = false"
					@change="onSubmissionMessageChange" />
				<NcRichText
					v-else
					role="textbox"
					aria-multiline="true"
					:aria-readonly="formArchived ? 'true' : undefined"
					aria-describedby="forms-submission-message-description"
					:aria-label="t('forms', 'Custom submission message')"
					class="submission-message__output"
					tabindex="0"
					dir="auto"
					:text="form.submissionMessage ?? ''"
					useExtendedMarkdown
					@focus="onEditSubmissionMessage" />
				<div
					id="forms-submission-message-description"
					class="submission-message__description">
					{{
						t(
							'forms',
							'Message to show after a user submitted the form. Please note that the message will not be translated!',
						)
					}}
				</div>
			</div>

			<template v-if="appConfig.allowConfirmationEmail">
				<NcFormBox>
					<NcFormBoxSwitch
						:modelValue="form.confirmationEmailEnabled"
						:label="t('forms', 'Send confirmation email to respondents')"
						:disabled="formArchived || locked"
						@update:modelValue="onConfirmationEmailEnabledChange" />
				</NcFormBox>
				<div
					v-show="form.confirmationEmailEnabled && !formArchived"
					class="settings-div--indent confirmation-email">
					<NcNoteCard
						v-if="confirmationEmailErrorText"
						:type="confirmationEmailNoteCardType"
						:text="confirmationEmailErrorText" />
					<div
						v-if="emailQuestionCount > 0"
						class="confirmation-email__recipient">
						<label
							for="confirmation-email-recipient"
							class="confirmation-email__label">
							{{ t('forms', 'Recipient field') }}
						</label>
						<NcSelect
							inputId="confirmation-email-recipient"
							:modelValue="selectedConfirmationEmailQuestionOption"
							:disabled="locked || emailQuestionCount === 1"
							:options="confirmationEmailQuestionOptions"
							:placeholder="t('forms', 'Select an email field')"
							class="confirmation-email__select"
							label="label"
							:searchable="false"
							:clearable="false"
							trackBy="id"
							@update:modelValue="
								onConfirmationEmailQuestionIdSelectionChange
							" />
					</div>
					<p class="confirmation-email__placeholder-hint">
						{{ t('forms', 'Available placeholders:') }}
						<code>{formTitle}</code>, <code>{formDescription}</code>,
						{{ t('forms', 'and field labels.') }}
					</p>
					<NcInputField
						v-model="confirmationEmailSubject"
						:disabled="locked || isConfirmationEmailConfigurationBlocked"
						:maxlength="255"
						:placeholder="
							t('forms', 'Thank you for your {formTitle} submission')
						"
						:label="t('forms', 'Email subject')"
						class="confirmation-email__input"
						@blur="onConfirmationEmailSubjectChange" />
					<NcTextArea
						v-model="confirmationEmailBody"
						:disabled="locked || isConfirmationEmailConfigurationBlocked"
						:placeholder="emailBodyPlaceholder"
						:label="t('forms', 'Email body')"
						:maxlength="8192"
						class="confirmation-email__textarea"
						@blur="onConfirmationEmailBodyChange" />
				</div>
			</template>
		</NcFormGroup>

		<NcFormGroup v-if="isCurrentUserOwner" :label="t('forms', 'Owner actions')">
			<div class="owner-actions">
				<NcButton
					v-if="!locked"
					:disabled="formArchived"
					:title="t('forms', 'Only you can edit or unlock it.')"
					@click="onFormLockChange(true)">
					<template #icon>
						<NcIconSvgWrapper :svg="IconLock" />
					</template>
					{{ t('forms', 'Lock form permanently') }}
				</NcButton>
				<TransferOwnership
					:locked="locked"
					:isOwner="isCurrentUserOwner"
					:form="form" />
			</div>
		</NcFormGroup>
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm, FormsQuestion } from '../../types/Entities.d.ts'

import { getCurrentUser } from '@nextcloud/auth'
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { vOnClickOutside as ClickOutside } from '@vueuse/components'
import {
	computed,
	defineComponent,
	nextTick,
	onBeforeUnmount,
	onMounted,
	reactive,
	ref,
	watch,
} from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcFormGroup from '@nextcloud/vue/components/NcFormGroup'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import PillMenu from '../PillMenu.vue'
import TransferOwnership from './TransferOwnership.vue'
import IconArchiveFill from '../../../img/symbols/archive-fill.svg?raw'
import IconArchive from '../../../img/symbols/archive.svg?raw'
import IconBlockFill from '../../../img/symbols/block-fill.svg?raw'
import IconBlock from '../../../img/symbols/block.svg?raw'
import IconLock from '../../../img/symbols/lock.svg?raw'
import IconLockOpenFill from '../../../img/symbols/lock_open-fill.svg?raw'
import IconLockOpen from '../../../img/symbols/lock_open.svg?raw'
import svgLockOpen from '../../../img/symbols/lock_open.svg?raw'
import { useShareTypes } from '../../composables/useShareTypes.ts'
import { FormState } from '../../models/Constants.ts'
import { getPages } from '../../utils/Sections.ts'
import { getShuffleJumpWarning, getShuffleParts } from '../../utils/Shuffle.ts'

const formsAppName = 'forms'
const INPUT_FORMAT = 'YYYY-MM-DDTHH:mm'

type ConfirmationEmailQuestionOption = {
	id: number
	label: string
}

interface SettingsAppConfig {
	allowComments: boolean
	allowConfirmationEmail: boolean
	[key: string]: unknown
}

export default defineComponent({
	components: {
		NcButton,
		NcInputField,
		NcCheckboxRadioSwitch,
		NcFormBox,
		NcFormBoxSwitch,
		NcFormGroup,
		NcIconSvgWrapper,
		NcNoteCard,
		NcRichText,
		NcSelect,
		NcTextArea,
		PillMenu,
		TransferOwnership,
	},

	directives: {
		ClickOutside,
	},

	props: {
		form: {
			type: Object as PropType<FormsForm>,
			required: true,
		},

		locked: {
			type: Boolean,
			required: true,
		},

		lockedUntil: {
			type: String,
			default: '',
		},
	},

	emits: ['update:formProp'],

	setup(props, { emit }) {
		/** Largest expiration timestamp and number of responses the server accepts */
		const maxInteger = 2147483647
		const expirationDateMax = new Date(maxInteger * 1000)
		const { SHARE_TYPES } = useShareTypes()
		const appConfig = ref<SettingsAppConfig>(
			loadState(formsAppName, 'appConfig') as SettingsAppConfig,
		)
		const maxStringLengths = ref<Record<string, number>>(
			loadState(formsAppName, 'maxStringLengths'),
		)
		const editMessage = ref(false)
		const submissionMessageInput = ref<HTMLTextAreaElement | null>(null)
		const confirmationEmailSubject = ref('')
		const confirmationEmailBody = ref('')
		const isCurrentUserOwner = computed(
			() => getCurrentUser()?.uid === props.form.ownerId,
		)

		/**
		 * If the form has a custom submission message or the user wants to add one (settings switch)
		 */
		const hasCustomSubmissionMessage = computed(
			() =>
				props.form?.submissionMessage !== undefined
				&& props.form?.submissionMessage !== null,
		)
		const hasPublicLink = computed(
			() =>
				props.form.shares.filter(
					(share) => share.shareType === SHARE_TYPES.SHARE_TYPE_LINK,
				).length !== 0,
		)

		/**
		 * Submit Multiple is disabled, if it cannot be controlled.
		 */
		const disableSubmitMultiple = computed(
			() => hasPublicLink.value || props.form.isAnonymous,
		)
		const disableSubmitMultipleExplanation = computed(() => {
			if (disableSubmitMultiple.value) {
				return t(
					'forms',
					'This can not be controlled, if the form has a public link or stores responses anonymously.',
				)
			}
			return ''
		})

		// If disabled, submitMultiple will be casted to true
		const submitMultiple = computed(
			() => disableSubmitMultiple.value || props.form.submitMultiple,
		)
		const formExpires = computed(() => props.form.expires !== 0)
		const formOpens = computed(() => props.form.opens > 0)
		const formArchived = computed(
			() => props.form.state === FormState.FormArchived,
		)
		const stateOptions = computed(() => [
			{
				id: FormState.FormActive,
				title: t('forms', 'Open'),
				ariaLabel: t('forms', 'Open'),
				icon: IconLockOpen,
				iconActive: IconLockOpenFill,
				disabled: formArchived.value || props.locked,
			},
			{
				id: FormState.FormClosed,
				title: t('forms', 'Closed'),
				ariaLabel: t('forms', 'Closed'),
				icon: IconBlock,
				iconActive: IconBlockFill,
				disabled:
					props.locked
					|| (formArchived.value && !isCurrentUserOwner.value),
			},
			{
				id: FormState.FormArchived,
				title: t('forms', 'Archived'),
				ariaLabel: t('forms', 'Archived'),
				icon: IconArchive,
				iconActive: IconArchiveFill,
				disabled: props.locked || !isCurrentUserOwner.value,
			},
		])
		const activeStateOption = computed(
			() =>
				stateOptions.value.find((option) => option.id === props.form.state)
				?? stateOptions.value[0],
		)
		const hasMaxSubmissions = computed(
			() =>
				props.form.maxSubmissions !== null
				&& props.form.maxSubmissions !== undefined,
		)
		const maxSubmissionsInput = ref(String(props.form.maxSubmissions ?? 1))
		watch(
			() => [props.form.id, props.form.maxSubmissions],
			() => {
				maxSubmissionsInput.value = String(props.form.maxSubmissions ?? 1)
			},
		)
		const maxSubmissionsValid = computed(() => {
			const maxSubmissions = Number(maxSubmissionsInput.value)
			return (
				Number.isInteger(maxSubmissions)
				&& maxSubmissions >= 1
				&& maxSubmissions <= maxInteger
			)
		})
		const maxSubmissionsHelp = computed(() =>
			maxSubmissionsValid.value
				? undefined
				: t('forms', 'Enter a whole number from 1 to {max}', {
						max: maxInteger,
					}),
		)
		const isExpired = computed(
			() => props.form.expires && moment().unix() > props.form.expires,
		)
		const expirationDate = computed(() =>
			moment(props.form.expires, 'X').toDate(),
		)
		const isOpened = computed(() => props.form.opens <= moment().unix())
		// An opening date needs some time before the form expires
		const canSetOpeningDate = computed(
			() =>
				!formExpires.value
				|| props.form.expires > moment().add(10, 'minutes').unix(),
		)
		const openingDate = computed(() => moment(props.form.opens, 'X').toDate())
		// The form has to open at least five minutes before it expires
		const openingDateMin = computed(() => moment().startOf('minute').toDate())
		const openingDateMax = computed(() =>
			formExpires.value
				? moment(props.form.expires, 'X').subtract(5, 'minutes').toDate()
				: expirationDateMax,
		)
		const expirationDateMin = computed(() =>
			moment
				.max(moment(), moment(props.form.opens, 'X').add(5, 'minutes'))
				.startOf('minute')
				.toDate(),
		)

		/**
		 * Format a date as the value of a `datetime-local` input
		 *
		 * @param date the date
		 */
		const toInputValue = (date: Date): string =>
			moment(date).locale('en').format(INPUT_FORMAT)

		const dateDrafts = reactive({
			opens: toInputValue(openingDate.value),
			expires: toInputValue(expirationDate.value),
		})
		const dateErrors = reactive({ opens: '', expires: '' })
		watch([() => props.form.id, () => props.form.opens], () => {
			dateDrafts.opens = toInputValue(openingDate.value)
			dateErrors.opens = ''
		})
		watch([() => props.form.id, () => props.form.expires], () => {
			dateDrafts.expires = toInputValue(expirationDate.value)
			dateErrors.expires = ''
		})

		/**
		 * Show the submission message field in place of its preview and focus it.
		 */
		function onEditSubmissionMessage(): void {
			if (formArchived.value) {
				return
			}
			editMessage.value = true
			nextTick(() => submissionMessageInput.value?.focus())
		}

		const emailBodyPlaceholder = computed(() =>
			t(
				'forms',
				'Hello,\n\nThank you for submitting the form "{formTitle}".\n\nBest regards',
			),
		)
		const confirmationEmailQuestions = computed(() => {
			const questions = props.form?.questions || []
			return questions.filter(
				(question: FormsQuestion) =>
					question.type === 'short'
					&& question.extraSettings?.validationType === 'email',
			)
		})
		const emailQuestionCount = computed(
			() => confirmationEmailQuestions.value.length,
		)
		const selectedConfirmationEmailQuestion = computed(() => {
			const selectedQuestion = confirmationEmailQuestions.value.find(
				(question: FormsQuestion) =>
					question.id === props.form.confirmationEmailQuestionId,
			)
			if (selectedQuestion) {
				return selectedQuestion
			}

			if (
				props.form.confirmationEmailQuestionId === null
				&& emailQuestionCount.value === 1
			) {
				return confirmationEmailQuestions.value[0]
			}
			return null
		})
		const selectedConfirmationEmailQuestionId = computed(
			() =>
				props.form.confirmationEmailQuestionId
				?? selectedConfirmationEmailQuestion.value?.id
				?? '',
		)
		const confirmationEmailQuestionLabel = (question: FormsQuestion): string =>
			question.text || t('forms', 'Untitled question')
		const confirmationEmailQuestionOptions = computed(() =>
			confirmationEmailQuestions.value.map((question) => ({
				id: question.id,
				label: confirmationEmailQuestionLabel(question),
			})),
		)
		const selectedConfirmationEmailQuestionOption = computed(
			() =>
				confirmationEmailQuestionOptions.value.find(
					(question) =>
						question.id === selectedConfirmationEmailQuestionId.value,
				) || null,
		)
		const requiresConfirmationEmailQuestionIdSelection = computed(
			() =>
				emailQuestionCount.value > 1
				&& !selectedConfirmationEmailQuestion.value,
		)
		const confirmationEmailErrorText = computed(() => {
			if (emailQuestionCount.value === 0) {
				return t(
					'forms',
					'Add at least one email field before confirmation emails can be used.',
				)
			}

			if (requiresConfirmationEmailQuestionIdSelection.value) {
				return t(
					'forms',
					'Select which email field should receive confirmation emails before finishing this setup.',
				)
			}

			return ''
		})
		const confirmationEmailNoteCardType = computed<'warning' | 'info'>(() => {
			if (requiresConfirmationEmailQuestionIdSelection.value) {
				return 'warning'
			}
			return 'info'
		})
		const isConfirmationEmailConfigurationBlocked = computed(
			() =>
				props.form.confirmationEmailEnabled
				&& (emailQuestionCount.value === 0
					|| requiresConfirmationEmailQuestionIdSelection.value),
		)

		/**
		 * Datepicker timestamp to string
		 *
		 * @param datetime the datepicker Date
		 * @return
		 */
		const stringifyDate = (datetime: Date): string => {
			const date = moment(datetime).format('LLL')
			if (isExpired.value) {
				return t(
					'forms',
					'Expired on {date}',
					{ date },
					{ escape: false, sanitize: false },
				)
			}
			return t(
				'forms',
				'Expires on {date}',
				{ date },
				{ escape: false, sanitize: false },
			)
		}

		/**
		 * Opening datepicker timestamp to string
		 *
		 * @param datetime the datepicker Date
		 */
		const stringifyOpeningDate = (datetime: Date): string => {
			const date = moment(datetime).format('LLL')
			if (isOpened.value) {
				return t(
					'forms',
					'Opened on {date}',
					{ date },
					{ escape: false, sanitize: false },
				)
			}
			return t(
				'forms',
				'Opens on {date}',
				{ date },
				{ escape: false, sanitize: false },
			)
		}

		/**
		 * Form expires timestamp to Date of the datepicker
		 *
		 * @param value the expires timestamp
		 * @return
		 */
		const parseTimestampToDate = (value: number): Date =>
			moment(value, 'X').toDate()

		const saveConfirmationEmailQuestionId = (
			selectedQuestionId: number | null,
		): void => {
			if (props.form.confirmationEmailQuestionId === selectedQuestionId) {
				return
			}
			emit(
				'update:formProp',
				'confirmationEmailQuestionId',
				selectedQuestionId,
			)
		}
		watch(
			() => props.form.confirmationEmailSubject,
			(val) => {
				confirmationEmailSubject.value = val || ''
			},
			{ immediate: true },
		)
		watch(
			() => props.form.confirmationEmailBody,
			(val) => {
				confirmationEmailBody.value = val || ''
			},
			{ immediate: true },
		)

		/**
		 * Choose the recipient of the confirmation email again after a change of the form was saved,
		 * if the chosen question is no email question any more or if there is only one to choose.
		 * Nothing is chosen while the form is locked or archived.
		 *
		 * @param formId the id of the saved form
		 */
		const onFormSaved = async (formId: unknown): Promise<void> => {
			await nextTick()
			if (formId !== props.form.id || props.locked || formArchived.value) {
				return
			}
			const selectedRecipientId = props.form.confirmationEmailQuestionId
			const hasValidSelectedRecipient =
				selectedRecipientId !== null
				&& confirmationEmailQuestions.value.some(
					(question) => question.id === selectedRecipientId,
				)

			if (selectedRecipientId !== null && !hasValidSelectedRecipient) {
				if (emailQuestionCount.value === 1) {
					saveConfirmationEmailQuestionId(
						confirmationEmailQuestions.value[0].id,
					)
				} else {
					saveConfirmationEmailQuestionId(null)
				}
				return
			}

			if (
				props.form.confirmationEmailEnabled
				&& emailQuestionCount.value === 1
				&& props.form.confirmationEmailQuestionId === null
			) {
				saveConfirmationEmailQuestionId(
					confirmationEmailQuestions.value[0].id,
				)
			}
		}
		onMounted(() => subscribe('forms:last-updated:set', onFormSaved))
		onBeforeUnmount(() => unsubscribe('forms:last-updated:set', onFormSaved))

		/**
		 * Save Form-Properties
		 *
		 * @param checked New Checkbox/Switch Value to use
		 */
		const onAnonChange = (checked: boolean): void => {
			emit('update:formProp', 'isAnonymous', checked)
		}
		const onSubmitMultipleChange = (checked: boolean): void => {
			emit('update:formProp', 'submitMultiple', checked)
		}
		const onAllowEditSubmissionsChange = (checked: boolean): void => {
			emit('update:formProp', 'allowEditSubmissions', checked)
		}
		const onAllowCommentsChange = (checked: boolean): void => {
			emit('update:formProp', 'allowComments', checked)
		}
		const onShuffleQuestionsChange = (checked: boolean): void => {
			emit('update:formProp', 'shuffleQuestions', checked)
		}
		const shuffleParts = computed(() =>
			getShuffleParts(props.form.questions ?? []),
		)
		const shuffleJumpWarning = computed(() =>
			props.form.shuffleQuestions
				? getShuffleJumpWarning(shuffleParts.value)
				: '',
		)
		const shuffleQuestionsHint = computed<string>(() => {
			const parts = shuffleParts.value.filter(
				({ shuffled, blocked }) => shuffled || blocked,
			)
			const hasSections = shuffleParts.value.some(
				({ sectionId }) => sectionId !== null,
			)
			if (parts.length > 0 && parts.every(({ blocked }) => blocked)) {
				return hasSections
					? t(
							'forms',
							'No questions are shuffled: every section has jumps or content blocks between questions.',
						)
					: t(
							'forms',
							'No questions are shuffled while the form has jumps or content blocks between questions.',
						)
			}
			if (!hasSections) {
				return t(
					'forms',
					'Each respondent gets the questions in a random order. Content blocks at the beginning or end of the form stay in place.',
				)
			}
			const hint = t(
				'forms',
				'Each respondent gets the questions in a random order. Sections keep their order, and content blocks at the beginning or end of a section stay in place.',
			)
			return parts.some(({ blocked }) => blocked)
				? hint
						+ ' '
						+ t(
							'forms',
							'Questions in sections with jumps, or with content blocks between questions, keep their order.',
						)
				: hint
		})
		const hasPages = computed<boolean>(
			() => getPages(props.form.questions ?? []).length > 1,
		)
		const onShowProgressBarChange = (checked: boolean): void => {
			emit('update:formProp', 'showProgressBar', checked)
		}
		const onFormOpensChange = (checked: boolean): void => {
			let opens = 0
			if (checked) {
				const inOneHour = moment().add(1, 'hour').unix()
				const beforeExpiration = props.form.expires - 5 * 60
				opens = formExpires.value
					? Math.min(inOneHour, beforeExpiration)
					: inOneHour
			}
			emit('update:formProp', 'opens', opens)
		}

		const onFormExpiresChange = (checked: boolean): void => {
			if (checked) {
				const start = moment.max(moment(), moment(props.form.opens, 'X'))
				emit('update:formProp', 'expires', start.add(1, 'hour').unix())
			} else {
				emit('update:formProp', 'expires', 0)
			}
		}
		const onShowExpirationChange = (checked: boolean): void => {
			emit('update:formProp', 'showExpiration', checked)
		}

		/**
		 * Save an entered date. An empty field gets the saved date back, a date outside the allowed range shows an error.
		 *
		 * @param key the form property of the date
		 */
		const saveDate = (key: 'opens' | 'expires'): void => {
			const saved = toInputValue(
				key === 'opens' ? openingDate.value : expirationDate.value,
			)
			const min =
				key === 'opens' ? openingDateMin.value : expirationDateMin.value
			const max = key === 'opens' ? openingDateMax.value : expirationDateMax
			dateErrors[key] = ''
			if (!dateDrafts[key]) {
				dateDrafts[key] = saved
				return
			}
			if (props.locked || dateDrafts[key] === saved) {
				return
			}
			const date = moment(dateDrafts[key], INPUT_FORMAT)
			if (date.isBefore(min) || date.isAfter(max)) {
				dateErrors[key] = t('forms', 'Enter a date from {min} to {max}', {
					min: moment(min).format('LLL'),
					max: moment(max).format('LLL'),
				})
				return
			}
			emit('update:formProp', key, date.unix())
		}
		const onMaxSubmissionsChange = (checked: boolean): void => {
			emit('update:formProp', 'maxSubmissions', checked ? 1 : null)
		}
		const onMaxSubmissionsValueChange = (value: string | number): void => {
			if (maxSubmissionsValid.value) {
				emit('update:formProp', 'maxSubmissions', Number(value))
			}
		}
		const onFormStateChange = (option: { id: string | number }): void => {
			emit('update:formProp', 'state', option.id)
		}
		const onFormLockChange = (locked: boolean): void => {
			emit('update:formProp', 'lockedUntil', locked ? 0 : null)
		}
		const onSubmissionMessageChange = (event: Event): void => {
			emit(
				'update:formProp',
				'submissionMessage',
				(event.target as HTMLTextAreaElement).value,
			)
		}

		/**
		 * Enable or disable the whole custom submission message
		 * Disabled means the value is set to null.
		 */
		const onUpdateHasCustomSubmissionMessage = (): void => {
			if (hasCustomSubmissionMessage.value) {
				emit('update:formProp', 'submissionMessage', null)
			} else {
				emit('update:formProp', 'submissionMessage', '')
			}
		}
		const onConfirmationEmailEnabledChange = (checked: boolean): void => {
			if (
				checked
				&& props.form.confirmationEmailQuestionId === null
				&& emailQuestionCount.value === 1
			) {
				saveConfirmationEmailQuestionId(
					confirmationEmailQuestions.value[0].id,
				)
			}
			emit('update:formProp', 'confirmationEmailEnabled', checked)
		}
		const onConfirmationEmailSubjectChange = (): void => {
			emit(
				'update:formProp',
				'confirmationEmailSubject',
				confirmationEmailSubject.value,
			)
		}
		const onConfirmationEmailBodyChange = (): void => {
			emit(
				'update:formProp',
				'confirmationEmailBody',
				confirmationEmailBody.value,
			)
		}
		const onConfirmationEmailQuestionIdSelectionChange = (
			option: ConfirmationEmailQuestionOption | null,
		): void => {
			const questionId = option?.id ?? null
			if (questionId === null) {
				return
			}
			saveConfirmationEmailQuestionId(questionId)
		}

		return {
			t,
			SHARE_TYPES,
			appConfig,
			maxStringLengths,
			editMessage,
			submissionMessageInput,
			onEditSubmissionMessage,
			svgLockOpen,
			IconLock,
			confirmationEmailSubject,
			confirmationEmailBody,
			isCurrentUserOwner,
			hasCustomSubmissionMessage,
			disableSubmitMultiple,
			disableSubmitMultipleExplanation,
			hasPublicLink,
			submitMultiple,
			formExpires,
			formOpens,
			canSetOpeningDate,
			formArchived,
			stateOptions,
			activeStateOption,
			hasMaxSubmissions,
			maxSubmissionsHelp,
			maxSubmissionsInput,
			maxSubmissionsValid,
			isExpired,
			isOpened,
			expirationDate,
			openingDate,
			openingDateMin,
			openingDateMax,
			expirationDateMax,
			expirationDateMin,
			maxInteger,
			emailBodyPlaceholder,
			emailQuestionCount,
			confirmationEmailQuestions,
			selectedConfirmationEmailQuestion,
			selectedConfirmationEmailQuestionId,
			confirmationEmailQuestionOptions,
			selectedConfirmationEmailQuestionOption,
			confirmationEmailErrorText,
			confirmationEmailNoteCardType,
			requiresConfirmationEmailQuestionIdSelection,
			isConfirmationEmailConfigurationBlocked,
			confirmationEmailQuestionLabel,
			stringifyDate,
			stringifyOpeningDate,
			parseTimestampToDate,
			onAnonChange,
			onSubmitMultipleChange,
			onAllowEditSubmissionsChange,
			onAllowCommentsChange,
			onShuffleQuestionsChange,
			shuffleQuestionsHint,
			shuffleJumpWarning,
			hasPages,
			onShowProgressBarChange,
			onFormOpensChange,
			onFormExpiresChange,
			onShowExpirationChange,
			toInputValue,
			dateDrafts,
			dateErrors,
			saveDate,
			onMaxSubmissionsChange,
			onMaxSubmissionsValueChange,
			onFormStateChange,
			onFormLockChange,
			onSubmissionMessageChange,
			onUpdateHasCustomSubmissionMessage,
			onConfirmationEmailEnabledChange,
			onConfirmationEmailSubjectChange,
			onConfirmationEmailBodyChange,
			onConfirmationEmailQuestionIdSelectionChange,
			saveConfirmationEmailQuestionId,
		}
	},
})
</script>

<style lang="scss" scoped>
@use '../../scssmixins/colorScheme.scss' as *;
@use '../../scssmixins/markdownOutput.scss' as *;

.settings-div--indent {
	@include color-scheme;
	padding-inline: calc(
		var(--border-radius-element) + var(--default-grid-baseline)
	);
}

.settings-div--indent :deep(input[aria-invalid='true']) {
	appearance: textfield;

	&::-webkit-inner-spin-button {
		appearance: none;
	}
}

.settings-div--indent .settings-hint {
	padding-inline: 0;
}

.owner-actions {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
}

.settings-hint {
	margin: 0;
	padding-inline: calc(
		var(--border-radius-element) + var(--default-grid-baseline)
	);
	color: var(--color-text-maxcontrast);
}

.sidebar-tabs__content {
	display: flex;
	flex-direction: column;
	gap: calc(6 * var(--default-grid-baseline));
}

.submission-message {
	&__description {
		color: var(--color-text-maxcontrast);
		font-size: 13px;
	}

	&__input,
	&__output {
		width: 100%;
		min-height: 100px;
		line-height: 24px;
	}

	&__output {
		@include markdown-output;
		padding: 12px;
		margin-block: 3px;
		border: 2px solid var(--color-border-maxcontrast);
		border-radius: var(--border-radius-large);

		&:hover {
			border-color: var(--color-primary-element);
		}
	}
}

.confirmation-email {
	&__recipient {
		margin-bottom: calc(var(--default-grid-baseline) * 3);
	}

	&__label {
		display: block;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
		margin-bottom: var(--default-grid-baseline);
		font-weight: 600;
		color: var(--color-text-maxcontrast);
	}

	&__placeholder-hint {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		margin-top: calc(var(--default-grid-baseline) * 2);
	}

	&__select {
		width: 100%;

		// NcSelect sets min-width: 260px with two-class specificity; double
		// our class to win the cascade without !important.
		&#{&} {
			min-width: 0;
		}
	}

	&__input,
	&__textarea {
		width: 100%;
		margin-top: calc(var(--default-grid-baseline) * 3);
	}
}
</style>

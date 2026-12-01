<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<Question
		v-bind="questionProps"
		:titlePlaceholder="answerType.titlePlaceholder"
		:warningInvalid="answerType.warningInvalid"
		v-on="commonListeners">
		<div class="question-media" :class="{ 'question-media--edit': !readOnly }">
			<img
				v-if="isImage && url && !isExternal"
				:src="mediaSrc"
				:alt="alt"
				class="question-media__image"
				referrerpolicy="no-referrer"
				loading="lazy" />

			<template v-else-if="!isImage && url">
				<video
					v-if="!isExternal && !videoFailed"
					:src="mediaSrc"
					:aria-label="alt || undefined"
					class="question-media__video"
					controls
					preload="metadata"
					@error="videoFailed = true" />
				<div v-else-if="player" class="question-media__player">
					<iframe
						v-if="playerLoaded"
						:src="player.src"
						:title="alt || player.provider"
						allow="autoplay; fullscreen; picture-in-picture"
						referrerpolicy="strict-origin"
						sandbox="allow-scripts allow-same-origin allow-presentation allow-popups" />
					<div v-else class="question-media__consent">
						<p>
							{{
								t(
									'forms',
									'This video is hosted by {provider}. Playing it here lets {provider} see your IP address and may set cookies.',
									{ provider: player.provider },
								)
							}}
						</p>
						<NcButton variant="primary" @click="playerLoaded = true">
							{{ t('forms', 'Play video') }}
						</NcButton>
					</div>
				</div>
				<a
					:href="url"
					class="question-media__link"
					target="_blank"
					rel="noopener noreferrer external">
					{{ alt || url }}
				</a>
			</template>

			<p v-else-if="!url" class="question-media__empty">
				{{
					isImage
						? t('forms', 'No image address set yet.')
						: t('forms', 'No video address set yet.')
				}}
			</p>

			<template v-if="!readOnly">
				<NcTextField
					:label="t('forms', 'Address')"
					:helperText="
						isImage
							? t(
									'forms',
									'Use the link of an image shared publicly from this Nextcloud.',
								)
							: t(
									'forms',
									'Videos shared publicly from this Nextcloud play directly in the form. YouTube and Vimeo videos play once the respondent agrees. Other addresses are shown as a link.',
								)
					"
					placeholder="https://"
					:modelValue="url"
					@update:modelValue="onUrlChange" />
				<NcTextField
					:label="
						isImage
							? t('forms', 'Description for screen readers')
							: t('forms', 'Link text')
					"
					:modelValue="alt"
					@update:modelValue="onAltChange" />
				<NcNoteCard v-if="isImage && isExternal" type="error">
					{{
						t(
							'forms',
							'This image is on another site and will not be shown. Only images shared publicly from this Nextcloud can be shown.',
						)
					}}
				</NcNoteCard>
			</template>
		</div>
	</Question>
</template>

<script lang="ts">
import { t } from '@nextcloud/l10n'
import { generateUrl, getRootUrl } from '@nextcloud/router'
import { computed, defineComponent, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import Question from './Question.vue'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'

/**
 * Get the privacy-friendly player of a YouTube or Vimeo video address
 *
 * @param address the address of the video
 * @return the player's provider name and source, or null for any other address
 */
function toPlayer(address: string): { provider: string; src: string } | null {
	let parsed: URL
	try {
		parsed = new URL(address)
	} catch {
		return null
	}
	const host = parsed.hostname.replace(/^(www|m)\./, '')

	if (['youtube.com', 'youtube-nocookie.com', 'youtu.be'].includes(host)) {
		const id =
			host === 'youtu.be'
				? parsed.pathname.split('/')[1]
				: (parsed.searchParams.get('v')
					?? parsed.pathname.match(
						/^\/(?:embed|shorts|live)\/([^/]+)/,
					)?.[1])
		return id && /^[\w-]{11}$/.test(id)
			? {
					provider: 'YouTube',
					src: `https://www.youtube-nocookie.com/embed/${id}?autoplay=1`,
				}
			: null
	}

	if (['vimeo.com', 'player.vimeo.com'].includes(host)) {
		const id = parsed.pathname.match(/^\/(?:video\/)?(\d+)/)?.[1]
		return id
			? {
					provider: 'Vimeo',
					src: `https://player.vimeo.com/video/${id}?dnt=1&autoplay=1`,
				}
			: null
	}

	return null
}

/**
 * Get the address that serves the file itself, turning the link of a public share on
 * this instance into the share's download address
 *
 * @param address the address entered for the block
 * @return the download address for a public share link, otherwise the address itself
 */
function toMediaSrc(address: string): string {
	let parsed: URL
	try {
		parsed = new URL(address, window.location.origin)
	} catch {
		return address
	}
	if (
		parsed.origin !== window.location.origin
		|| !parsed.pathname.startsWith(getRootUrl() + '/')
	) {
		return address
	}
	const token = parsed.pathname
		.slice(getRootUrl().length)
		.match(/^(?:\/index\.php)?\/s\/([A-Za-z0-9]+)\/?$/)?.[1]
	return token ? generateUrl('/s/{token}/download', { token }) : address
}

export default defineComponent({
	name: 'QuestionMedia',

	components: {
		NcButton,
		NcNoteCard,
		NcTextField,
		Question,
	},

	props: QUESTION_PROPS,
	emits: QUESTION_EMITS,

	setup(props, { emit }) {
		const question = useQuestion(props, { emit })

		const extraSettings = computed(
			() => (props.extraSettings as Record<string, unknown> | undefined) ?? {},
		)

		const isImage = computed(
			() =>
				(props.answerType as { mediaKind?: string })?.mediaKind !== 'video',
		)

		const url = computed<string>(() => (extraSettings.value.url as string) || '')
		const alt = computed<string>(() => (extraSettings.value.alt as string) || '')

		/**
		 * Whether the address points somewhere other than this instance; such images
		 * are blocked by the content security policy.
		 */
		const isExternal = computed<boolean>(() => {
			if (!url.value) {
				return false
			}
			try {
				return (
					new URL(url.value, window.location.origin).origin
					!== window.location.origin
				)
			} catch {
				return false
			}
		})

		const mediaSrc = computed(() => toMediaSrc(url.value))
		const player = computed(() => toPlayer(url.value))
		const playerLoaded = ref(false)
		const videoFailed = ref(false)
		watch(url, () => {
			playerLoaded.value = false
			videoFailed.value = false
		})

		/**
		 * @param value the new address
		 */
		function onUrlChange(value: string | number): void {
			question.onExtraSettingsChange({ url: String(value) || null })
		}

		/**
		 * Display-only blocks take no answer, so they are always valid.
		 *
		 * @return true
		 */
		async function validate(): Promise<boolean> {
			return true
		}

		/**
		 * @param value the new description or link text
		 */
		function onAltChange(value: string | number): void {
			question.onExtraSettingsChange({ alt: String(value) || null })
		}

		return {
			...question,
			alt,
			isExternal,
			isImage,
			mediaSrc,
			onAltChange,
			onUrlChange,
			player,
			playerLoaded,
			t,
			url,
			validate,
			videoFailed,
		}
	},
})
</script>

<style lang="scss" scoped>
.question-media {
	display: flex;
	flex-direction: column;
	gap: 8px;

	&--edit {
		width: calc(100% - var(--default-clickable-area));
		margin-inline-start: -12px;
	}

	&__image {
		align-self: flex-start;
		border-radius: var(--border-radius);
		max-height: 400px;
		max-width: 100%;
		object-fit: contain;
	}

	&__video {
		align-self: flex-start;
		max-width: 100%;
		max-height: 400px;
		border-radius: var(--border-radius-large);
		background-color: var(--color-background-dark);
	}

	&__player {
		max-width: 100%;
		border-radius: var(--border-radius-large);
		background-color: var(--color-background-dark);

		iframe {
			display: block;
			width: 100%;
			aspect-ratio: 16 / 9;
			border: none;
			border-radius: inherit;
		}
	}

	&__consent {
		display: flex;
		flex-direction: column;
		aspect-ratio: 16 / 9;
		align-items: center;
		justify-content: center;
		gap: 12px;
		padding: 16px;
		text-align: center;
	}

	&__link {
		align-self: flex-start;
		text-decoration: underline;
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>

<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="question-media">
		<template v-if="url">
			<img
				v-if="mediaType === 'image' && !mediaFailed"
				:src="mediaSrc"
				:alt="alt"
				class="question-media__image"
				referrerpolicy="no-referrer"
				loading="lazy"
				@error="mediaFailed = true" />
			<div v-else-if="player" class="question-media__player">
				<iframe
					v-if="playerLoaded"
					ref="playerFrame"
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
					<NcButton
						variant="primary"
						:aria-label="
							alt
								? t('forms', 'Play video: {title}', { title: alt })
								: undefined
						"
						@click="playVideo">
						{{ t('forms', 'Play video') }}
					</NcButton>
				</div>
			</div>
			<video
				v-else-if="mediaType === 'video' && !mediaFailed"
				:key="captionsSrc"
				:src="mediaSrc"
				:aria-label="alt || undefined"
				class="question-media__video"
				controls
				preload="none"
				@error.self="mediaFailed = true">
				<track
					v-if="captionsSrc"
					default
					kind="captions"
					:label="t('forms', 'Captions')"
					:src="captionsSrc"
					@error="captionsFailed = true" />
			</video>
			<audio
				v-else-if="mediaType === 'audio' && !mediaFailed"
				:src="mediaSrc"
				:aria-label="alt || undefined"
				class="question-media__audio"
				controls
				preload="none"
				@error="mediaFailed = true" />
			<a
				v-if="link && (!showsFile || mediaFailed)"
				:href="link"
				class="question-media__link"
				target="_blank"
				rel="noopener noreferrer external">
				{{ alt || url }}
			</a>
		</template>

		<div
			v-if="!readOnly"
			class="question-media__fields"
			role="group"
			:aria-label="
				t('forms', 'Image, video or audio of question number {index}', {
					index,
				})
			">
			<NcTextField
				ref="urlField"
				:label="t('forms', 'Address of an image, video or audio')"
				:helperText="
					t(
						'forms',
						'Images, videos and audio shared publicly from this instance are shown in the form, YouTube and Vimeo videos once the respondent agrees. Other addresses are shown as a link.',
					)
				"
				placeholder="https://"
				:modelValue="urlInput"
				@update:modelValue="onUrlInput"
				@paste="address.onPaste"
				@blur="address.commit()"
				@keydown.enter="address.commit()" />
			<NcTextField
				v-if="urlInput"
				:label="
					showsFile
						? t('forms', 'Description for screen readers')
						: t('forms', 'Link text')
				"
				:modelValue="alt"
				@update:modelValue="onAltChange" />
			<NcTextField
				v-if="showsFile && mediaType === 'video'"
				:label="t('forms', 'Address of the captions')"
				:error="captionsFailed"
				:helperText="
					captionsFailed
						? t(
								'forms',
								'The captions cannot be shown. Enter the public share link of a WebVTT file (.vtt) on this instance.',
							)
						: t(
								'forms',
								'Public share link of a WebVTT file (.vtt) on this instance',
							)
				"
				placeholder="https://"
				:modelValue="captionsInput"
				@update:modelValue="onCaptionsInput"
				@paste="captionsAddress.onPaste"
				@blur="captionsAddress.commit()"
				@keydown.enter="captionsAddress.commit()" />
			<NcNoteCard v-if="editable" type="warning" showAlert>
				{{
					t(
						'forms',
						'Everyone who can open this form can use this share link to change or delete the file. To prevent this, share the file with a link that only allows viewing.',
					)
				}}
			</NcNoteCard>
			<NcNoteCard v-if="mediaType === 'audio'" type="info">
				{{
					t(
						'forms',
						'Add a transcript of the audio to the description, so that everyone can follow it.',
					)
				}}
			</NcNoteCard>
			<NcNoteCard v-else-if="mediaType === 'video'" type="info">
				{{
					t(
						'forms',
						'The video needs captions for people who cannot hear it. If it shows something important that is not spoken, use a version with audio description.',
					)
				}}
			</NcNoteCard>
		</div>
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsMedia } from '../../types/Entities.d.ts'

import { t } from '@nextcloud/l10n'
import { computed, defineComponent, nextTick, onDeactivated, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { useMediaAddressInput } from '../../composables/useMediaAddressInput.ts'
import { getShareToken, toMediaSrc } from '../../utils/MediaSrc.ts'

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

export default defineComponent({
	name: 'QuestionMedia',

	components: {
		NcButton,
		NcNoteCard,
		NcTextField,
	},

	props: {
		/**
		 * The image, video or audio item, or null for none
		 */
		media: {
			type: Object as PropType<FormsMedia | null>,
			default: null,
		},

		/**
		 * Show the item only, without the fields to change it
		 */
		readOnly: {
			type: Boolean,
			default: false,
		},

		/**
		 * The number of the question, naming the fields to change the item
		 */
		index: {
			type: Number,
			default: 0,
		},
	},

	emits: ['update:media'],

	setup(props, { emit, expose }) {
		const url = computed<string>(() => props.media?.url || '')
		const alt = computed<string>(() => props.media?.alt || '')
		const mediaType = computed(() => props.media?.type ?? null)
		const editable = computed(() => props.media?.editable === true)
		const link = computed(() =>
			/^https?:\/\//i.test(url.value) ? url.value : '',
		)

		const mediaSrc = computed(() => toMediaSrc(url.value, mediaType.value))
		const player = computed(() =>
			mediaType.value === 'video' ? toPlayer(url.value) : null,
		)
		const showsFile = computed(
			() =>
				!player.value
				&& ['image', 'video', 'audio'].includes(mediaType.value ?? ''),
		)
		const playerLoaded = ref(false)
		const playerFrame = ref<HTMLIFrameElement | null>(null)
		const urlField = ref<{ focus: () => void } | null>(null)
		const urlInput = ref(url.value)
		const mediaFailed = ref(false)
		const captions = computed<string>(() => props.media?.captions || '')
		const captionsSrc = computed(() =>
			getShareToken(captions.value)
				? toMediaSrc(captions.value, mediaType.value)
				: '',
		)
		const captionsInput = ref(captions.value)
		const captionsFailed = ref(false)
		watch(
			captions,
			() => {
				captionsInput.value = captions.value
				captionsFailed.value = !!captions.value && !captionsSrc.value
			},
			{ immediate: true },
		)
		watch(url, () => {
			urlInput.value = url.value
			playerLoaded.value = false
			mediaFailed.value = false
		})
		onDeactivated(() => {
			playerLoaded.value = false
		})

		/**
		 * Load the player after the respondent agreed and move the focus to it
		 */
		async function playVideo(): Promise<void> {
			playerLoaded.value = true
			await nextTick()
			playerFrame.value?.focus()
		}

		/**
		 * Save the entered address once it differs from the saved one; its type is unknown until the server has
		 * detected it
		 */
		function commitUrl(): void {
			if (urlInput.value === url.value) {
				return
			}
			emit(
				'update:media',
				urlInput.value || alt.value
					? {
							url: urlInput.value || null,
							alt: alt.value || null,
							type: null,
						}
					: null,
			)
		}

		const address = useMediaAddressInput(commitUrl)

		/**
		 * Save the entered address of the captions once it differs from the saved one
		 */
		function commitCaptions(): void {
			if (captionsInput.value !== captions.value) {
				emit('update:media', {
					...props.media,
					captions: captionsInput.value || null,
				})
			}
		}

		const captionsAddress = useMediaAddressInput(commitCaptions)

		/**
		 * @param value the new address of the captions
		 */
		function onCaptionsInput(value: string | number): void {
			captionsInput.value = String(value)
			captionsAddress.onInput(captionsInput.value)
		}

		/**
		 * @param value the new address
		 */
		function onUrlInput(value: string | number): void {
			urlInput.value = String(value)
			address.onInput(urlInput.value)
		}

		/**
		 * @param value the new description or link text
		 */
		function onAltChange(value: string | number): void {
			emit('update:media', { ...props.media, alt: String(value) || null })
		}

		expose({
			/**
			 * Move the focus to the address field
			 */
			focus: () => urlField.value?.focus(),
		})

		return {
			address,
			alt,
			captionsAddress,
			captionsFailed,
			captionsInput,
			captionsSrc,
			editable,
			mediaType,
			link,
			mediaFailed,
			mediaSrc,
			onAltChange,
			onCaptionsInput,
			onUrlInput,
			player,
			playerFrame,
			playerLoaded,
			playVideo,
			showsFile,
			t,
			url,
			urlField,
			urlInput,
		}
	},
})
</script>

<style lang="scss" scoped>
.question-media {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin-block: 8px;

	&__image {
		align-self: flex-start;
		border-radius: var(--border-radius);
		max-height: 400px;
		max-width: 100%;
		object-fit: contain;
	}

	&__video {
		width: 100%;
		aspect-ratio: 16 / 9;
		border-radius: var(--border-radius-large);
		background-color: var(--color-background-dark);

		// Browsers leave out captions that do not fit above the controls
		&:has(track) {
			min-height: 200px;
		}

		&::cue {
			font-size: max(1em, 14px);
		}
	}

	&__audio {
		width: 100%;
		max-width: 500px;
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

	&__fields {
		display: flex;
		flex-direction: column;
		gap: 8px;
	}

	&__link {
		align-self: flex-start;
		line-height: 24px;
		text-decoration: underline;
	}
}
</style>

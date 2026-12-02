/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Ref } from 'vue'

import { nextTick, ref } from 'vue'

/**
 * Switch a Markdown text field between its rendered preview and the text field.
 *
 * @param field The text field shown while editing
 * @param onEdit Called once the text field is shown, before it is focused
 */
export function useMarkdownPreview(
	field: Ref<HTMLTextAreaElement | null>,
	onEdit?: () => void,
) {
	const isEditing = ref(false)

	/**
	 * Show the text field and focus it with the caret at the end. Clicks on a
	 * link in the preview and focus by pointer are ignored; the pointer opens
	 * the field through its click event.
	 *
	 * @param event The click or focus event on the preview or the text field
	 */
	function startEditing(event?: Event): void {
		const target = event?.target as Element | null | undefined
		if (
			isEditing.value
			|| target?.closest?.('a')
			|| (event?.type === 'focus' && !target?.matches?.(':focus-visible'))
		) {
			return
		}
		isEditing.value = true
		nextTick(() => {
			onEdit?.()
			const end = field.value?.value.length ?? 0
			field.value?.focus()
			field.value?.setSelectionRange(end, end)
		})
	}

	/**
	 * Show the preview again, unless the field lost focus because the window did.
	 *
	 * @param event The blur event of the text field
	 */
	function stopEditing(event?: FocusEvent): void {
		if (event?.relatedTarget || document.hasFocus()) {
			isEditing.value = false
		}
	}

	return { isEditing, startEditing, stopEditing }
}

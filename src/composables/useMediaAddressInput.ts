/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import debounce from 'debounce'
import { onBeforeUnmount } from 'vue'
import { MEDIA_URL_DEBOUNCE_MS } from '../models/Constants.ts'

/**
 * Commit the address entered in a media address field at once when it is pasted or emptied, on Enter and when
 * leaving the field, and while it is typed only after {@link MEDIA_URL_DEBOUNCE_MS} without a keystroke
 *
 * @param commit commits the entered address; `explicit` is true for a paste and for commits the field marks as
 *               explicit, such as on Enter
 */
export function useMediaAddressInput(commit: (explicit: boolean) => void) {
	let pasted = false
	const commitTyped = debounce(() => commitNow(), MEDIA_URL_DEBOUNCE_MS)

	/**
	 * Commit the entered address now
	 *
	 * @param explicit whether the user asked for the commit, such as with Enter
	 */
	function commitNow(explicit = false): void {
		pasted = false
		commitTyped.clear()
		commit(explicit)
	}

	/**
	 * Take an input of the address field
	 *
	 * @param value the entered address
	 */
	function onInput(value: string): void {
		if (pasted || value === '') {
			commitNow(pasted)
		} else {
			commitTyped()
		}
	}

	/**
	 * Commit the input that this paste brings at once
	 */
	function onPaste(): void {
		pasted = true
		setTimeout(() => {
			pasted = false
		})
	}

	onBeforeUnmount(() => commitTyped.clear())

	return {
		commit: commitNow,
		onInput,
		onPaste,
		cancel: () => commitTyped.clear(),
	}
}

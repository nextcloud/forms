/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Ref } from 'vue'

import { nextTick, onBeforeUnmount, onMounted, watch } from 'vue'

/**
 * Keep the label of the details column of a forms list above the details of its rows, whose distance from the
 * end of the row depends on the actions of the row.
 *
 * @param section The element of the list, holding its `.forms-list__header` and its rows.
 * @param source Data whose change re-renders the rows.
 */
export function useColumnHeader(
	section: Ref<HTMLElement | null>,
	source: () => unknown,
): void {
	const align = (): void => {
		const label = section.value?.querySelector<HTMLElement>(
			'.forms-list__header-details',
		)
		const details = section.value?.querySelector<HTMLElement>(
			'.list-item-details__details',
		)
		if (!label || !details) {
			return
		}
		label.style.paddingInlineEnd = '0'
		const labelBox = label.getBoundingClientRect()
		const detailsBox = details.getBoundingClientRect()
		const offset =
			getComputedStyle(label).direction === 'rtl'
				? detailsBox.left - labelBox.left
				: labelBox.right - detailsBox.right
		label.style.paddingInlineEnd = `${Math.max(0, offset)}px`
	}

	const observer = new ResizeObserver(align)
	onMounted(() => {
		if (section.value) {
			observer.observe(section.value)
		}
		align()
	})
	onBeforeUnmount(() => observer.disconnect())
	watch(source, () => nextTick(align), { flush: 'post' })
}

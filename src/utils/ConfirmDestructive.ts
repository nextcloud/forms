/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IDialogSeverity } from '@nextcloud/dialogs'

import { getDialogBuilder } from '@nextcloud/dialogs'

/**
 * Move the focus from an open actions menu to the button that opened it.
 */
export function focusMenuButton(): void {
	const menu = document.activeElement?.closest('[role="menu"]')
	if (menu) {
		document.querySelector<HTMLElement>(`[aria-controls="${menu.id}"]`)?.focus()
	}
}

/**
 * Ask to confirm a destructive action, with the confirm button styled as destructive. Closing
 * the dialog returns the focus to where it was, or to the button of the actions menu it was in.
 *
 * @param options the dialog options
 * @param options.name the heading of the dialog
 * @param options.text the text of the dialog
 * @param options.labelConfirm the label of the destructive button
 * @param options.labelReject the label of the other button
 * @param options.severity the severity of the dialog
 * @return `true` for the destructive button, `false` for the other button, `null` if the dialog was closed
 */
export default async function confirmDestructive(options: {
	name: string
	text: string
	labelConfirm: string
	labelReject: string
	severity?: IDialogSeverity
}): Promise<boolean | null> {
	focusMenuButton()
	const opener = document.activeElement as HTMLElement | null
	let result: boolean | null = null
	const builder = getDialogBuilder(options.name)
		.setText(options.text)
		.setButtons([
			{
				label: options.labelReject,
				callback: () => {
					result = false
				},
			},
			{
				label: options.labelConfirm,
				variant: 'error',
				callback: () => {
					result = true
				},
			},
		])
	if (options.severity) {
		builder.setSeverity(options.severity)
	}
	await builder
		.build()
		.show()
		.catch(() => {})
	if (!document.activeElement || document.activeElement === document.body) {
		opener?.focus()
	}
	return result
}

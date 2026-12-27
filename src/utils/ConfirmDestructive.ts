/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IDialogSeverity } from '@nextcloud/dialogs'

import { getDialogBuilder } from '@nextcloud/dialogs'

/**
 * Ask to confirm a destructive action, with the confirm button styled as destructive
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
	return result
}

/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { App } from 'vue'
import type { FormReference } from './types/FormReference.d.ts'

import { registerWidget } from '@nextcloud/vue/functions/registerReference'

const widgets = new Map<HTMLElement, { app?: App }>()

registerWidget(
	'forms_form',
	async (el, { richObject }) => {
		const widget: { app?: App } = {}
		widgets.set(el, widget)
		const [{ createApp }, { default: FormReferenceWidget }] = await Promise.all([
			import('vue'),
			import('./views/FormReferenceWidget.vue'),
		])
		if (widgets.get(el) !== widget) {
			return
		}
		widget.app = createApp(FormReferenceWidget, {
			reference: richObject as unknown as FormReference,
		})
		widget.app.mount(el)
	},
	(root) => {
		for (const [el, { app }] of widgets) {
			if (root.contains(el)) {
				app?.unmount()
				widgets.delete(el)
			}
		}
	},
	{ hasInteractiveView: false },
)

/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { App, Component } from 'vue'
import type { FormReference } from './types/FormReference.d.ts'

import { getCurrentUser } from '@nextcloud/auth'
import {
	NcCustomPickerRenderResult,
	registerCustomPickerElement,
	registerWidget,
} from '@nextcloud/vue/functions/registerReference'

const apps = new Map<HTMLElement, { app?: App }>()

/**
 * Load a component and mount it, unless the element is destroyed in the meantime
 *
 * @param el the element to mount to
 * @param load imports the component
 * @param props the props of the component
 * @return the root element of the component, or the given element if nothing is mounted
 */
async function mount(
	el: HTMLElement,
	load: () => Promise<{ default: Component }>,
	props?: Record<string, unknown>,
): Promise<HTMLElement> {
	const entry: { app?: App } = {}
	apps.set(el, entry)
	const [{ createApp }, { default: component }] = await Promise.all([
		import('vue'),
		load(),
	])
	if (apps.get(el) !== entry) {
		return el
	}
	entry.app = createApp(component, props)
	return entry.app.mount(el).$el
}

/**
 * Unmount the components in an element
 *
 * @param root the element passed to mount, or one around it
 */
function unmount(root: HTMLElement): void {
	for (const [el, { app }] of apps) {
		if (root.contains(el)) {
			app?.unmount()
			apps.delete(el)
		}
	}
}

registerWidget(
	'forms_form',
	async (el, { richObject }) => {
		await mount(el, () => import('./views/FormReferenceWidget.vue'), {
			reference: richObject as unknown as FormReference,
		})
	},
	unmount,
	{ hasInteractiveView: false },
)

if (getCurrentUser()) {
	registerCustomPickerElement(
		'forms',
		async (el) =>
			new NcCustomPickerRenderResult(
				await mount(el, () => import('./views/FormPicker.vue')),
				{},
			),
		unmount,
		'normal',
	)
}

/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { App } from 'vue'

import { t } from '@nextcloud/l10n'
import { registerWidget } from '@nextcloud/vue/functions/registerReference'
import logger from './utils/Logger.ts'

import 'vite/modulepreload-polyfill'

/** The embedded forms by the element they are rendered in, null while the editor is being loaded */
const apps = new Map<HTMLElement, { app: App | null }>()

/**
 * Tell the user that the editor is not available
 *
 * @param element The element to show the message in.
 */
function showLoadingError(element: HTMLElement): void {
	const message = document.createElement('p')
	message.setAttribute('role', 'alert')
	message.style.padding = 'calc(4 * var(--default-grid-baseline))'
	message.style.whiteSpace = 'pre-line'
	message.textContent = [
		t('forms', 'An error occurred while loading the form'),
		t('forms', 'Please reload the page or try again later.'),
	].join('\n')
	element.replaceChildren(message)
}

/**
 * Show a form
 *
 * @param element The element to render the form in.
 * @param widget The resolved reference.
 * @param widget.richObject The id and the hash of the form.
 */
async function render(
	element: HTMLElement,
	{ richObject }: { richObject: Record<string, unknown> },
): Promise<void> {
	destroy(element)
	const embed: { app: App | null } = { app: null }
	apps.set(element, embed)

	try {
		const { createTeamPageForm } = await import('./teamPageForm.ts')
		if (apps.get(element) === embed) {
			embed.app = createTeamPageForm(
				Number(richObject.id),
				String(richObject.hash),
			)
			embed.app.mount(element)
		}
	} catch (error) {
		logger.error('Could not load the editor', { error })
		showLoadingError(element)
	}
}

/**
 * Remove the form in an element, which may be an ancestor of the one it was rendered in
 *
 * @param element The element.
 */
function destroy(element: HTMLElement): void {
	for (const [root, { app }] of apps) {
		if (element.contains(root)) {
			apps.delete(root)
			app?.unmount()
		}
	}
}

registerWidget('forms_team_form', render, destroy)

/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { App } from 'vue'

import { translate, translatePlural } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { createApp } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import TeamPageForm from './TeamPageForm.vue'
import { viewRoutes } from './routes.ts'

/**
 * Create the app that shows a form on the page of a team. It knows only the editor and the responses of that form, all
 * other links leave the page, and it keeps its own history.
 *
 * @param id The id of the form.
 * @param hash The hash of the form.
 */
export function createTeamPageForm(id: number, hash: string): App {
	const app = createApp(TeamPageForm, { id })
	app.config.globalProperties.t = translate
	app.config.globalProperties.n = translatePlural
	app.use(
		createRouter({
			history: createMemoryHistory(generateUrl('/apps/forms')),
			routes: viewRoutes.map((route) => ({
				...route,
				path: route.path.replace(':hash', `:hash(${hash})`),
			})),
		}),
	)
	return app
}

/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createAppConfig } from '@nextcloud/vite-config'
import { join, resolve } from 'path'
import { build } from 'vite'

/**
 * Builds the script of the link previews and the Smart Picker after the app, see vite.reference.config.js
 */
function buildReference() {
	let mode
	return {
		name: 'forms-build-reference',
		apply: 'build',
		configResolved(config) {
			mode = config.mode
		},
		buildStart() {
			for (const file of [
				'reference.ts',
				'views/FormPicker.vue',
				'views/FormReferenceWidget.vue',
			]) {
				this.addWatchFile(resolve('src', file))
			}
		},
		async writeBundle() {
			await build({ configFile: resolve('vite.reference.config.js'), mode })
		},
	}
}

export default createAppConfig(
	{
		emptyContent: resolve(join('src', 'emptyContent.ts')),
		main: resolve(join('src', 'main.ts')),
		submit: resolve(join('src', 'submit.ts')),
		settings: resolve(join('src', 'settings.ts')),
	},
	{
		config: {
			plugins: [buildReference()],
			build: {
				cssCodeSplit: false,
				rollupOptions: {
					output: {
						manualChunks: {
							vendor: ['vue', 'vue-router'],
						},
					},
				},
			},
		},
	},
)

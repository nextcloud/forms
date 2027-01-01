/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createAppConfig } from '@nextcloud/vite-config'
import { join, resolve } from 'path'

/**
 * Builds the script of the link previews and the Smart Picker for the pages of other apps, with the styles in the chunks
 */
export default createAppConfig(
	{
		reference: resolve(join('src', 'reference.ts')),
	},
	{
		emptyOutputDirectory: false,
		inlineCSS: { relativeCSSInjection: true },
	},
)

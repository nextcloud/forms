/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsHeaderImage } from './Entities.d.ts'

/**
 * The data of a link preview, see lib/Reference/FormReferenceProvider.php
 */
export interface FormReference {
	title: string
	link: string
	color: string | null
	opens: number
	expires: number
	isArchived: boolean
	isClosed: boolean
	isLimitReached: boolean
	hasResponded: boolean
	description: string
	headerImage: FormsHeaderImage | null
	headerImageVersion: string | null
	owner: { id: string | null; displayName: string } | null
	responseCount: number | null
	view: '' | 'submit' | 'edit' | 'results'
	links: {
		submit: string | null
		response: string | null
		edit: string | null
		results: string | null
	}
}

/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { InjectionKey } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { inject } from 'vue'

export interface TeamPage {
	takeLoadedForm: () => FormsForm | null
}

export const TEAM_PAGE_KEY: InjectionKey<TeamPage> = Symbol('teamPage')

/**
 * The page of a team that the form is embedded in, or null in the Forms app
 */
export function useTeamPage(): TeamPage | null {
	return inject(TEAM_PAGE_KEY, null)
}

/**
 * Whether the form is embedded in the page of a team, which owns the title and the main region of the page
 */
export function useIsOnTeamPage(): boolean {
	return useTeamPage() !== null
}

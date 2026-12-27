/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsShare } from '../types/Entities.d.ts'

import { t } from '@nextcloud/l10n'

/**
 * Who created a share, if they are no member of the team that owns the form any more
 *
 * @param share The share
 * @return The text, empty for every other share
 */
export function getFormerCreatorText(share: Partial<FormsShare>): string {
	if (!share.createdByFormerMember) {
		return ''
	}
	return share.creatorDisplayName
		? t(
				'forms',
				'Created by {name}, who left the team',
				{ name: share.creatorDisplayName },
				{ escape: false, sanitize: false },
			)
		: t('forms', 'Created by a former member of the team')
}

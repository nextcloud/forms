/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

/**
 * The autofill purposes of short answers, an empty one for the purpose of the input type.
 * Keep in sync with `SHORT_AUTOCOMPLETE` in lib/Constants.php
 */
export const autocompleteOptions = [
	{ id: '', label: t('forms', 'Automatic') },
	{ id: 'off', label: t('forms', 'Off') },
	{ id: 'name', label: t('forms', 'Full name') },
	{ id: 'given-name', label: t('forms', 'First name') },
	{ id: 'family-name', label: t('forms', 'Last name') },
	{ id: 'email', label: t('forms', 'Email address') },
	{ id: 'tel', label: t('forms', 'Phone number') },
	{ id: 'organization', label: t('forms', 'Organization') },
	{ id: 'address-line1', label: t('forms', 'Street and number') },
	{ id: 'postal-code', label: t('forms', 'Postal code') },
	{ id: 'address-level2', label: t('forms', 'Town or city') },
	{ id: 'country-name', label: t('forms', 'Country') },
]

/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { isAxiosError } from '@nextcloud/axios'

/**
 * The reason the server gives for refusing a request, undefined for other errors
 *
 * @param error the error of the request
 * @param statuses the statuses of a refusal
 */
export function getRefusal(
	error: unknown,
	statuses: number[] = [403],
): string | undefined {
	return isAxiosError(error) && statuses.includes(error.response?.status ?? 0)
		? error.response?.data?.ocs?.meta?.message || undefined
		: undefined
}

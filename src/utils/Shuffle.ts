/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The items in a random order (Fisher-Yates)
 *
 * @param input the items
 * @param random a function returning a number from 0 up to but excluding 1
 */
export function shuffleArray<T>(
	input: T[],
	random: () => number = Math.random,
): T[] {
	const shuffled = [...input]
	for (let index = shuffled.length - 1; index > 0; index--) {
		const other = Math.floor(random() * (index + 1))
		;[shuffled[index], shuffled[other]] = [shuffled[other], shuffled[index]]
	}
	return shuffled
}

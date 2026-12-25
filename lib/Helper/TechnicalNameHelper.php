<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Helper;

/**
 * The rule for technical names of questions and options, as in Tables: lower case letters,
 * digits and underscores, starting with a letter, at most 200 characters. Empty means no name.
 */
final class TechnicalNameHelper {
	public const MAX_LENGTH = 200;
	public const RESERVED_OPTION_NAMES = ['other'];
	public const INVALID_MESSAGE = 'Technical name must start with a lowercase letter and only contain lowercase letters, numbers, and underscores.';
	private const PATTERN = '/^[a-z][a-z0-9_]*$/D';

	/**
	 * Whether a non-empty name follows the rule
	 */
	public static function isValid(string $name): bool {
		return strlen($name) <= self::MAX_LENGTH && preg_match(self::PATTERN, $name) === 1;
	}

	/**
	 * The name itself when it is not taken, else the name with the first free suffix `_2`, `_3`, …,
	 * shortened so the result stays within the length limit
	 *
	 * @param string $name a non-empty name
	 * @param list<string> $taken names already used
	 */
	public static function freeName(string $name, array $taken): string {
		if (!in_array($name, $taken, true)) {
			return $name;
		}
		for ($i = 2; ; $i++) {
			$suffix = '_' . $i;
			$candidate = mb_substr($name, 0, self::MAX_LENGTH - strlen($suffix)) . $suffix;
			if (!in_array($candidate, $taken, true)) {
				return $candidate;
			}
		}
	}
}

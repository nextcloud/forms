<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Helper;

class OutputHelper {
	/**
	 * Prefix spreadsheet formula-like values so spreadsheet applications treat them as text.
	 */
	public static function escapeCsv(string $value): string {
		$hasFormula = preg_match('/^[\p{Cc}\p{Z}\x{FEFF}\x{202A}-\x{202E}\x{2066}-\x{2069}]*[=+\-@]/u', $value);
		if ($hasFormula === false) {
			return "'$value";
		}
		if ($value !== '' && (in_array($value[0], ["\t", "\r", "\n"], true) || $hasFormula === 1)) {
			return "'$value";
		}
		return $value;
	}

	/**
	 * Escape CSV values using the existing submissions export behavior.
	 */
	public static function escapeSubmissionCsv(string $value): string {
		if (preg_match('//u', $value) === false) {
			return "'$value";
		}
		if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
			return "'$value";
		}
		return $value;
	}

	/**
	 * Remove control and bidirectional formatting characters before writing text to a terminal.
	 */
	public static function printableText(string $text): string {
		$printable = preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
		if ($printable === null) {
			throw new \UnexpectedValueException('Invalid UTF-8 in terminal output');
		}
		return $printable;
	}
}

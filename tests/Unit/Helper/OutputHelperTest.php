<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Helper;

use OCA\Forms\Helper\OutputHelper;
use PHPUnit\Framework\Attributes\TestWith;
use Test\TestCase;

class OutputHelperTest extends TestCase {
	#[TestWith(['=SUM(A1)', "'=SUM(A1)"])]
	#[TestWith(['+1', "'+1"])]
	#[TestWith(['-1', "'-1"])]
	#[TestWith(['@test', "'@test"])]
	#[TestWith(["\ttext", "'\ttext"])]
	#[TestWith(["\rtext", "'\rtext"])]
	#[TestWith(["\ntext", "'\ntext"])]
	#[TestWith(["\x1b=title", "'\x1b=title"])]
	#[TestWith(["\u{202E}=title", "'\u{202E}=title"])]
	#[TestWith([' =title', "' =title"])]
	#[TestWith(['ordinary', 'ordinary'])]
	#[TestWith(['', ''])]
	public function testEscapeCsv(string $value, string $expected): void {
		$this->assertSame($expected, OutputHelper::escapeCsv($value));
	}

	public function testPrintableText(): void {
		$this->assertSame('Name[2Jvalue', OutputHelper::printableText("Name\x1b[2J\u{202E}value\n"));
	}

	public function testInvalidUtf8IsEscapedForCsv(): void {
		$this->assertSame("'\xFF", OutputHelper::escapeCsv("\xFF"));
	}

	public function testSubmissionCsvEscapingPreservesExistingBehavior(): void {
		$this->assertSame(' - item', OutputHelper::escapeSubmissionCsv(' - item'));
		$this->assertSame("\nvalue", OutputHelper::escapeSubmissionCsv("\nvalue"));
		$this->assertSame("'\xFF", OutputHelper::escapeSubmissionCsv("\xFF"));
	}

	public function testInvalidUtf8IsRejectedForTerminal(): void {
		$this->expectException(\UnexpectedValueException::class);
		OutputHelper::printableText("\xFF");
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Migration;

use OCA\Forms\Migration\Version060000Date20261213000000;
use OCA\Forms\Tests\Unit\CorrelationIdsTrait;
use Test\TestCase;

class Version060000Date20261213000000Test extends TestCase {
	use CorrelationIdsTrait;

	public function testConvertJumps(): void {
		$extraSettings = [
			'allowOtherAnswer' => true,
			'next' => 3,
			'goTo' => [
				['optionId' => 11, 'target' => 2],
				['optionId' => 12, 'target' => 'submit'],
				['optionId' => 13, 'target' => 2],
				['optionId' => 11, 'target' => 99],
				['other' => true, 'target' => 3],
				['value' => 1, 'target' => 2],
				'malformed',
			],
		];

		$this->assertSame([
			'allowOtherAnswer' => true,
			'next' => self::q(3),
			'goTo' => [
				['option' => self::o(11), 'target' => self::q(2)],
				['option' => self::o(12), 'target' => 'submit'],
				['other' => true, 'target' => self::q(3)],
				['value' => 1, 'target' => self::q(2)],
			],
		], Version060000Date20261213000000::convertJumps(
			$extraSettings,
			[2 => self::q(2), 3 => self::q(3)],
			[11 => self::o(11), 12 => self::o(12)],
		));
	}

	public function testConvertJumpsKeepsConvertedJumpsAndRemovesUnknownTargets(): void {
		$converted = ['next' => self::q(3), 'goTo' => [['option' => self::o(11), 'target' => 'submit']]];

		$this->assertSame($converted, Version060000Date20261213000000::convertJumps($converted, [], []));
		$this->assertSame(['goTo' => []], Version060000Date20261213000000::convertJumps(['next' => 9, 'goTo' => [['value' => 1, 'target' => 'end']]], [], []));
	}
}

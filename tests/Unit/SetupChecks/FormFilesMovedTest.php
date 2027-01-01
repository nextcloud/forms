<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\SetupChecks;

use OCA\Forms\BackgroundJob\MoveFormFilesJob;
use OCA\Forms\SetupChecks\FormFilesMoved;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\IL10N;
use OCP\SetupCheck\SetupResult;
use Test\TestCase;

class FormFilesMovedTest extends TestCase {
	private function runWithAttempts(array $attempts): SetupResult {
		$jobs = [];
		foreach ($attempts as $formId => $attempt) {
			$job = $this->createMock(IJob::class);
			$job->method('getArgument')->willReturn(['formId' => $formId, 'attempt' => $attempt]);
			$jobs[] = $job;
		}
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('getJobsIterator')->with(MoveFormFilesJob::class, null, 0)->willReturn($jobs);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		return (new FormFilesMoved($jobList, $l10n))->run();
	}

	public function testIsListedWithTheChecksOfForms(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$check = new FormFilesMoved($this->createMock(IJobList::class), $l10n);

		$this->assertSame(['forms', 'Files of moved forms'], [$check->getCategory(), $check->getName()]);
	}

	public function testRunningMovesAreFine(): void {
		$this->assertSame(SetupResult::SUCCESS, $this->runWithAttempts([7 => 1, 8 => 3])->getSeverity());
	}

	public function testListsFormsWhoseMoveKeepsFailing(): void {
		$result = $this->runWithAttempts([7 => 1, 8 => 4, 9 => 12]);
		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringEndsWith('Form IDs: 8, 9', (string)$result->getDescription());
	}
}

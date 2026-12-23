<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\PurgeTrashJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class PurgeTrashJobTest extends TestCase {
	private FormMapper&MockObject $formMapper;
	private FormsService&MockObject $formsService;
	private ConfigService&MockObject $configService;
	private LoggerInterface&MockObject $logger;
	private PurgeTrashJob $job;

	protected function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(10_000_000);
		$this->job = new PurgeTrashJob($this->formMapper, $this->formsService, $this->configService, $this->logger, $time);
	}

	public function testDeletesFormsPastTheRetention(): void {
		$first = Form::fromParams(['id' => 1, 'deletedAt' => 100]);
		$second = Form::fromParams(['id' => 2, 'deletedAt' => 200]);
		$this->configService->method('getTrashRetentionDays')->willReturn(10);
		$this->formMapper->expects($this->once())
			->method('findTrashedBefore')
			->with(10_000_000 - 10 * 86400, PurgeTrashJob::BATCH_SIZE)
			->willReturn([$first, $second]);
		$this->formMapper->method('findById')
			->willReturnCallback(fn (int $id, bool $includeTrashed): Form => [1 => $first, 2 => $second][$id]);
		$deleted = [];
		$this->formsService->expects($this->exactly(2))
			->method('deleteForm')
			->willReturnCallback(function (Form $form, string $cause) use (&$deleted): void {
				$this->assertSame(Constants::FORM_DELETE_CAUSE_RETENTION, $cause);
				$deleted[] = $form->getId();
			});

		self::invokePrivate($this->job, 'run', [null]);

		$this->assertSame([1, 2], $deleted);
	}

	public function testContinuesAfterAFailure(): void {
		$first = Form::fromParams(['id' => 1, 'deletedAt' => 100]);
		$second = Form::fromParams(['id' => 2, 'deletedAt' => 200]);
		$this->configService->method('getTrashRetentionDays')->willReturn(30);
		$this->formMapper->method('findTrashedBefore')->willReturn([$first, $second]);
		$this->formMapper->method('findById')
			->willReturnCallback(fn (int $id, bool $includeTrashed): Form => [1 => $first, 2 => $second][$id]);
		$deleted = [];
		$this->formsService->method('deleteForm')
			->willReturnCallback(function (Form $form) use (&$deleted): void {
				if ($form->getId() === 1) {
					throw new \RuntimeException('storage gone');
				}
				$deleted[] = $form->getId();
			});
		$this->logger->expects($this->once())
			->method('error')
			->with('Could not delete form {formId} from the trash', $this->callback(fn (array $context): bool => $context['formId'] === 1));

		self::invokePrivate($this->job, 'run', [null]);

		$this->assertSame([2], $deleted);
	}

	public function testSkipsFormsRestoredOrGoneSinceLoading(): void {
		$restored = Form::fromParams(['id' => 1, 'deletedAt' => 100]);
		$trashedAgain = Form::fromParams(['id' => 2, 'deletedAt' => 200]);
		$gone = Form::fromParams(['id' => 3, 'deletedAt' => 300]);
		$this->configService->method('getTrashRetentionDays')->willReturn(30);
		$this->formMapper->method('findTrashedBefore')->willReturn([$restored, $trashedAgain, $gone]);
		$this->formMapper->method('findById')
			->willReturnCallback(fn (int $id, bool $includeTrashed): Form => match ($id) {
				1 => Form::fromParams(['id' => 1]),
				2 => Form::fromParams(['id' => 2, 'deletedAt' => 10_000_000]),
				default => throw new DoesNotExistException('gone'),
			});
		$this->formsService->expects($this->never())->method('deleteForm');
		$this->logger->expects($this->never())->method('error');

		self::invokePrivate($this->job, 'run', [null]);
	}
}

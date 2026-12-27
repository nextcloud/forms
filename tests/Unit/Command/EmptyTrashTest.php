<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Command;

use OCA\Forms\Command\EmptyTrash;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class EmptyTrashTest extends TestCase {
	private FormMapper&MockObject $formMapper;
	private FormsService&MockObject $formsService;
	private CommandTester $tester;

	protected function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->tester = new CommandTester(new EmptyTrash($this->formMapper, $this->formsService));
	}

	private function trashed(int $id, ?int $deletedAt = 1000): Form {
		return Form::fromParams(['id' => $id, 'ownerId' => 'owner', 'deletedAt' => $deletedAt]);
	}

	public function testEmptyTrashOfUser(): void {
		$forms = [$this->trashed(1), $this->trashed(2)];
		$this->formMapper->expects($this->once())->method('findTrashedByOwnerId')->with('owner', 0)->willReturn($forms);
		$this->formMapper->expects($this->never())->method('findTrashedBefore');
		$this->formMapper->method('findById')->willReturnCallback(fn (int $id) => $this->trashed($id));
		$deleted = [];
		$this->formsService->expects($this->exactly(2))->method('deleteForm')
			->willReturnCallback(function (Form $form) use (&$deleted) {
				$deleted[] = $form->getId();
			});

		$this->assertSame(0, $this->tester->execute(['user-id' => 'owner']));
		$this->assertSame([1, 2], $deleted);
		$this->assertStringContainsString('Deleted 2 forms', $this->tester->getDisplay());
	}

	public function testKeepsFormsOfTeamsInTheTrashOfAUser(): void {
		$teamForm = Form::fromParams(['id' => 1, 'ownerId' => 'owner', 'teamId' => 'team1', 'deletedAt' => 1000]);
		$this->formMapper->method('findTrashedByOwnerId')->willReturn([$teamForm, $this->trashed(2)]);
		$this->formMapper->method('findById')->willReturnCallback(fn (int $id) => $this->trashed($id));
		$this->formsService->expects($this->once())->method('deleteForm')
			->with($this->callback(static fn (Form $form): bool => $form->getId() === 2));

		$this->assertSame(0, $this->tester->execute(['user-id' => 'owner']));
	}

	public function testEmptyTrashOfAllUsersInBatches(): void {
		$firstBatch = array_map(fn (int $id) => $this->trashed($id), range(1, EmptyTrash::BATCH_SIZE));
		$this->formMapper->expects($this->exactly(2))->method('findTrashedBefore')
			->with(PHP_INT_MAX, EmptyTrash::BATCH_SIZE)
			->willReturnOnConsecutiveCalls($firstBatch, [$this->trashed(501)]);
		$this->formMapper->expects($this->never())->method('findTrashedByOwnerId');
		$this->formMapper->method('findById')->willReturnCallback(fn (int $id) => $this->trashed($id));
		$this->formsService->expects($this->exactly(EmptyTrash::BATCH_SIZE + 1))->method('deleteForm');

		$this->assertSame(0, $this->tester->execute(['--all-users' => true]));
		$this->assertStringContainsString('Deleted 501 forms', $this->tester->getDisplay());
	}

	public function testSkipsFormsRestoredOrGoneMeanwhile(): void {
		$this->formMapper->method('findTrashedByOwnerId')->willReturn([$this->trashed(1), $this->trashed(2), $this->trashed(3)]);
		$this->formMapper->method('findById')->willReturnCallback(fn (int $id) => match ($id) {
			1 => $this->trashed(1, null),
			2 => throw new DoesNotExistException(''),
			default => $this->trashed($id),
		});
		$this->formsService->expects($this->once())->method('deleteForm')
			->with($this->callback(fn (Form $form) => $form->getId() === 3));

		$this->assertSame(0, $this->tester->execute(['user-id' => 'owner']));
		$this->assertStringContainsString('Deleted 1 form from', $this->tester->getDisplay());
	}

	public function testContinuesAfterAFailureAndReportsIt(): void {
		$this->formMapper->method('findTrashedByOwnerId')->willReturn([$this->trashed(1), $this->trashed(2)]);
		$this->formMapper->method('findById')->willReturnCallback(fn (int $id) => $this->trashed($id));
		$this->formsService->expects($this->exactly(2))->method('deleteForm')
			->willReturnCallback(function (Form $form) {
				if ($form->getId() === 1) {
					throw new RuntimeException('storage unavailable');
				}
			});

		$this->assertSame(1, $this->tester->execute(['user-id' => 'owner']));
		$display = $this->tester->getDisplay();
		$this->assertStringContainsString('Could not delete form 1: storage unavailable', $display);
		$this->assertStringContainsString('Deleted 1 form from', $display);
	}

	public function testStopsWhenNothingInABatchCanBeDeleted(): void {
		$batch = array_map(fn (int $id) => $this->trashed($id), range(1, EmptyTrash::BATCH_SIZE));
		$this->formMapper->expects($this->once())->method('findTrashedBefore')->willReturn($batch);
		$this->formMapper->method('findById')->willReturnCallback(fn (int $id) => $this->trashed($id));
		$this->formsService->method('deleteForm')->willThrowException(new RuntimeException('locked'));

		$this->assertSame(1, $this->tester->execute(['--all-users' => true]));
	}

	public function testRequiresUserOrAllUsers(): void {
		$this->formMapper->expects($this->never())->method('findTrashedBefore');
		$this->formMapper->expects($this->never())->method('findTrashedByOwnerId');

		$this->assertSame(1, $this->tester->execute([]));
		$this->assertSame(1, $this->tester->execute(['user-id' => 'owner', '--all-users' => true]));
	}
}

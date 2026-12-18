<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Controller;

use OCA\Forms\Constants;
use OCA\Forms\Controller\LabelApiController;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\Label;
use OCA\Forms\Db\LabelMapper;
use OCA\Forms\Exception\NoSuchFormException;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\DB\Exception;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class LabelApiControllerTest extends TestCase {
	private LabelApiController $controller;
	private LabelMapper|MockObject $labelMapper;
	private FormLabelMapper|MockObject $formLabelMapper;
	private FormsService|MockObject $formsService;

	public function setUp(): void {
		parent::setUp();
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('currentUser');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$this->labelMapper = $this->createMock(LabelMapper::class);
		$this->formLabelMapper = $this->createMock(FormLabelMapper::class);
		$this->formsService = $this->createMock(FormsService::class);

		$this->controller = new LabelApiController(
			'forms',
			$this->createMock(IRequest::class),
			$userSession,
			$this->labelMapper,
			$this->formLabelMapper,
			$this->formsService,
		);
	}

	private static function label(int $id, string $name, int $sortOrder = 0): Label {
		$label = new Label();
		$label->setId($id);
		$label->setUserId('currentUser');
		$label->setName($name);
		$label->setSortOrder($sortOrder);
		$label->resetUpdatedFields();
		return $label;
	}

	public function testGetLabels(): void {
		$this->labelMapper->expects($this->once())
			->method('findByUser')
			->with('currentUser')
			->willReturn([self::label(2, 'Team'), self::label(1, 'Events', 1)]);

		$this->assertEquals(
			new DataResponse([['id' => 2, 'name' => 'Team'], ['id' => 1, 'name' => 'Events']]),
			$this->controller->getLabels(),
		);
	}

	public function testCreateLabel(): void {
		$this->labelMapper->method('findByUser')->willReturn([self::label(1, 'Team', 4), self::label(2, 'Events', 2)]);
		$this->labelMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Label $label): Label {
				$this->assertSame('currentUser', $label->getUserId());
				$this->assertSame('Surveys', $label->getName());
				$this->assertSame(5, $label->getSortOrder());
				$label->setId(3);
				return $label;
			});

		$this->assertEquals(
			new DataResponse(['id' => 3, 'name' => 'Surveys'], Http::STATUS_CREATED),
			$this->controller->createLabel('  Surveys '),
		);
	}

	public function testCreateFirstLabel(): void {
		$this->labelMapper->method('findByUser')->willReturn([]);
		$this->labelMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Label $label): Label {
				$this->assertSame(0, $label->getSortOrder());
				$label->setId(1);
				return $label;
			});

		$this->controller->createLabel('Team');
	}

	public static function dataInvalidName(): array {
		return [
			'empty' => ['  '],
			'only Unicode spaces' => ["\u{00A0}\u{3000}"],
			'too long' => [str_repeat('ä', Constants::MAX_STRING_LENGTHS['labelName'] + 1)],
			'used, other case' => ['team'],
		];
	}

	#[DataProvider('dataInvalidName')]
	public function testCreateLabelInvalidName(string $name): void {
		$this->labelMapper->method('findByUser')->willReturn([self::label(1, 'Team')]);
		$this->labelMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->controller->createLabel($name);
	}

	public function testCreateLabelLongestName(): void {
		$name = str_repeat('ä', Constants::MAX_STRING_LENGTHS['labelName']);
		$this->labelMapper->method('findByUser')->willReturn([]);
		$this->labelMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$this->controller->createLabel($name);
	}

	public function testCreateLabelTooMany(): void {
		$this->labelMapper->method('findByUser')->willReturn(array_map(
			fn (int $id) => self::label($id, 'Label ' . $id),
			range(1, Constants::MAX_LABELS_PER_USER),
		));
		$this->labelMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->controller->createLabel('One more');
	}

	public function testCreateLabelNameTakenMeanwhile(): void {
		$this->labelMapper->method('findByUser')->willReturn([]);
		$exception = $this->createMock(Exception::class);
		$exception->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$this->labelMapper->method('insert')->willThrowException($exception);

		$this->expectException(OCSBadRequestException::class);
		$this->controller->createLabel('Team');
	}

	public function testCreateLabelDatabaseError(): void {
		$this->labelMapper->method('findByUser')->willReturn([]);
		$exception = $this->createMock(Exception::class);
		$exception->method('getReason')->willReturn(Exception::REASON_CONNECTION_LOST);
		$this->labelMapper->method('insert')->willThrowException($exception);

		$this->expectException(Exception::class);
		$this->controller->createLabel('Team');
	}

	public function testUpdateLabel(): void {
		$label = self::label(1, 'Team');
		$this->labelMapper->expects($this->once())
			->method('findByIdAndUser')
			->with(1, 'currentUser')
			->willReturn($label);
		$this->labelMapper->method('findByUser')->willReturn([$label, self::label(2, 'Events')]);
		$this->labelMapper->expects($this->once())->method('update')->with($label)->willReturnArgument(0);

		$this->assertEquals(
			new DataResponse(['id' => 1, 'name' => 'team']),
			$this->controller->updateLabel(1, 'team'),
		);
	}

	public function testUpdateLabelNameOfOtherLabel(): void {
		$label = self::label(1, 'Team');
		$this->labelMapper->method('findByIdAndUser')->willReturn($label);
		$this->labelMapper->method('findByUser')->willReturn([$label, self::label(2, 'Events')]);
		$this->labelMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->controller->updateLabel(1, 'Events');
	}

	public function testUpdateLabelNotFound(): void {
		$this->labelMapper->method('findByIdAndUser')->willThrowException(new DoesNotExistException('not found'));
		$this->labelMapper->expects($this->never())->method('update');

		$this->expectException(OCSNotFoundException::class);
		$this->controller->updateLabel(9, 'Team');
	}

	public function testDeleteLabel(): void {
		$label = self::label(1, 'Team');
		$this->labelMapper->expects($this->once())
			->method('findByIdAndUser')
			->with(1, 'currentUser')
			->willReturn($label);
		$this->formLabelMapper->expects($this->once())->method('deleteByLabel')->with(1);
		$this->labelMapper->expects($this->once())->method('delete')->with($label);

		$this->assertEquals(new DataResponse(1), $this->controller->deleteLabel(1));
	}

	public function testDeleteLabelNotFound(): void {
		$this->labelMapper->method('findByIdAndUser')->willThrowException(new DoesNotExistException('not found'));
		$this->formLabelMapper->expects($this->never())->method('deleteByLabel');
		$this->labelMapper->expects($this->never())->method('delete');

		$this->expectException(OCSNotFoundException::class);
		$this->controller->deleteLabel(9);
	}

	public function testReorderLabels(): void {
		$team = self::label(1, 'Team', 0);
		$events = self::label(2, 'Events', 1);
		$surveys = self::label(3, 'Surveys', 2);
		$this->labelMapper->method('findByUser')->willReturn([$team, $events, $surveys]);
		$this->labelMapper->expects($this->once())
			->method('saveOrder')
			->with([$surveys, $events, $team]);

		$this->assertEquals(
			new DataResponse([
				['id' => 3, 'name' => 'Surveys'],
				['id' => 2, 'name' => 'Events'],
				['id' => 1, 'name' => 'Team'],
			]),
			$this->controller->reorderLabels([3, '99', 'x', 3, '2']),
		);
	}

	public function testSetFormLabels(): void {
		$form = new Form();
		$form->setId(5);
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5, Constants::PERMISSION_SUBMIT)
			->willReturn($form);
		$this->formsService->method('isFormListed')->with($form)->willReturn(true);
		$this->labelMapper->method('findByUser')->willReturn([self::label(1, 'Team'), self::label(2, 'Events')]);
		$this->formLabelMapper->expects($this->once())
			->method('setLabels')
			->with('currentUser', 5, [1, 2]);

		$this->assertEquals(new DataResponse([1, 2]), $this->controller->setFormLabels(5, [2, '1', 2, 7]));
	}

	public function testSetFormLabelsWithoutAccess(): void {
		$this->formsService->method('getFormIfAllowed')
			->willThrowException(new NoSuchFormException('User has no permissions to get this form', Http::STATUS_FORBIDDEN));
		$this->formLabelMapper->expects($this->never())->method('setLabels');

		$this->expectException(NoSuchFormException::class);
		$this->controller->setFormLabels(5, [1]);
	}

	public function testSetFormLabelsNotListed(): void {
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('isFormListed')->with($form)->willReturn(false);
		$this->formLabelMapper->expects($this->never())->method('setLabels');

		$this->expectException(OCSForbiddenException::class);
		$this->controller->setFormLabels(5, [1]);
	}

	public function testSetFormLabelsTooMany(): void {
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('isFormListed')->willReturn(true);
		$ids = range(1, Constants::MAX_LABELS_PER_FORM + 1);
		$this->labelMapper->method('findByUser')->willReturn(array_map(fn (int $id) => self::label($id, 'Label ' . $id), $ids));
		$this->formLabelMapper->expects($this->never())->method('setLabels');

		$this->expectException(OCSBadRequestException::class);
		$this->controller->setFormLabels(5, $ids);
	}
}

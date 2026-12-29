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
use OCA\Forms\Service\LabelService;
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
			new LabelService($this->labelMapper),
		);
	}

	private static function label(int $id, string $name, int $sortOrder = 0, string $type = Constants::LABEL_TYPE_CUSTOM): Label {
		$label = new Label();
		$label->setId($id);
		$label->setUserId('currentUser');
		$label->setName($name);
		$label->setSortOrder($sortOrder);
		$label->setType($type);
		$label->resetUpdatedFields();
		return $label;
	}

	private static function read(int $id, string $name, string $type = Constants::LABEL_TYPE_CUSTOM, bool $collapsed = false): array {
		return ['id' => $id, 'name' => $name, 'type' => $type, 'collapsed' => $collapsed];
	}

	public function testGetLabels(): void {
		$this->labelMapper->expects($this->once())
			->method('findOrCreateByUser')
			->with('currentUser')
			->willReturn([
				self::label(3, 'favorites', 0, Constants::LABEL_TYPE_FAVORITES),
				self::label(2, 'Team', 1),
				self::label(4, 'owned', 2, Constants::LABEL_TYPE_OWNED),
			]);

		$this->assertEquals(
			new DataResponse([
				self::read(3, '', Constants::LABEL_TYPE_FAVORITES),
				self::read(2, 'Team'),
				self::read(4, '', Constants::LABEL_TYPE_OWNED),
			]),
			$this->controller->getLabels(),
		);
	}

	public function testCreateLabelAfterLastLabel(): void {
		$this->labelMapper->method('findOrCreateByUser')->willReturn([
			self::label(5, 'favorites', 0, Constants::LABEL_TYPE_FAVORITES),
			self::label(1, 'Team', 1),
			self::label(2, 'Events', 2),
			self::label(4, 'owned', 3, Constants::LABEL_TYPE_OWNED),
		]);
		$this->labelMapper->expects($this->once())
			->method('insertAt')
			->willReturnCallback(function (Label $label): Label {
				$this->assertSame('currentUser', $label->getUserId());
				$this->assertSame('Surveys', $label->getName());
				$this->assertSame(Constants::LABEL_TYPE_CUSTOM, $label->getType());
				$this->assertSame(3, $label->getSortOrder());
				$label->setId(3);
				return $label;
			});

		$this->assertEquals(
			new DataResponse(self::read(3, 'Surveys'), Http::STATUS_CREATED),
			$this->controller->createLabel('  Surveys '),
		);
	}

	public function testCreateFirstLabelAfterFavorites(): void {
		$this->labelMapper->method('findOrCreateByUser')->willReturn([
			self::label(4, 'owned', 0, Constants::LABEL_TYPE_OWNED),
			self::label(5, 'favorites', 1, Constants::LABEL_TYPE_FAVORITES),
			self::label(6, 'shared', 2, Constants::LABEL_TYPE_SHARED),
		]);
		$this->labelMapper->expects($this->once())
			->method('insertAt')
			->willReturnCallback(function (Label $label): Label {
				$this->assertSame(2, $label->getSortOrder());
				$label->setId(3);
				return $label;
			});

		$this->controller->createLabel('Surveys');
	}

	public function testCreateLabelNameOfBuiltInSection(): void {
		$this->labelMapper->method('findOrCreateByUser')->willReturn([self::label(4, 'owned', 0, Constants::LABEL_TYPE_OWNED)]);
		$this->labelMapper->expects($this->once())->method('insertAt')->willReturnArgument(0);

		$this->controller->createLabel('owned');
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
		$this->labelMapper->method('findOrCreateByUser')->willReturn([self::label(1, 'Team')]);
		$this->labelMapper->expects($this->never())->method('insertAt');

		$this->expectException(OCSBadRequestException::class);
		$this->controller->createLabel($name);
	}

	public function testCreateLabelLongestName(): void {
		$name = str_repeat('ä', Constants::MAX_STRING_LENGTHS['labelName']);
		$this->labelMapper->method('findOrCreateByUser')->willReturn([self::label(4, 'owned', 0, Constants::LABEL_TYPE_OWNED)]);
		$this->labelMapper->expects($this->once())->method('insertAt')->willReturnArgument(0);

		$this->controller->createLabel($name);
	}

	public function testCreateLabelTooMany(): void {
		$this->labelMapper->method('findOrCreateByUser')->willReturn([
			self::label(1000, 'owned', 0, Constants::LABEL_TYPE_OWNED),
			...array_map(
				fn (int $id) => self::label($id, 'Label ' . $id),
				range(1, Constants::MAX_LABELS_PER_USER),
			),
		]);
		$this->labelMapper->expects($this->never())->method('insertAt');

		$this->expectException(OCSBadRequestException::class);
		$this->controller->createLabel('One more');
	}

	public function testCreateLabelNotTooManyWithBuiltInSections(): void {
		$this->labelMapper->method('findOrCreateByUser')->willReturn([
			self::label(1000, 'favorites', 0, Constants::LABEL_TYPE_FAVORITES),
			self::label(1001, 'owned', 0, Constants::LABEL_TYPE_OWNED),
			...array_map(
				fn (int $id) => self::label($id, 'Label ' . $id),
				range(1, Constants::MAX_LABELS_PER_USER - 1),
			),
		]);
		$this->labelMapper->expects($this->once())->method('insertAt')->willReturnArgument(0);

		$this->controller->createLabel('One more');
	}

	public function testCreateLabelNameTakenMeanwhile(): void {
		$this->labelMapper->method('findOrCreateByUser')->willReturn([self::label(4, 'owned', 0, Constants::LABEL_TYPE_OWNED)]);
		$exception = $this->createMock(Exception::class);
		$exception->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$this->labelMapper->method('insertAt')->willThrowException($exception);

		$this->expectException(OCSBadRequestException::class);
		$this->controller->createLabel('Team');
	}

	public function testCreateLabelDatabaseError(): void {
		$this->labelMapper->method('findOrCreateByUser')->willReturn([self::label(4, 'owned', 0, Constants::LABEL_TYPE_OWNED)]);
		$exception = $this->createMock(Exception::class);
		$exception->method('getReason')->willReturn(Exception::REASON_CONNECTION_LOST);
		$this->labelMapper->method('insertAt')->willThrowException($exception);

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
			new DataResponse(self::read(1, 'team')),
			$this->controller->updateLabel(1, 'team'),
		);
	}

	public function testUpdateBuiltInSection(): void {
		$this->labelMapper->method('findByIdAndUser')->willReturn(self::label(4, 'owned', 0, Constants::LABEL_TYPE_OWNED));
		$this->labelMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->controller->updateLabel(4, 'Mine');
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

	public function testDeleteBuiltInSection(): void {
		$this->labelMapper->method('findByIdAndUser')->willReturn(self::label(4, 'shared', 0, Constants::LABEL_TYPE_SHARED));
		$this->formLabelMapper->expects($this->never())->method('deleteByLabel');
		$this->labelMapper->expects($this->never())->method('delete');

		$this->expectException(OCSBadRequestException::class);
		$this->controller->deleteLabel(4);
	}

	public static function dataSetLabelCollapsed(): array {
		return [
			'collapse a label' => [Constants::LABEL_TYPE_CUSTOM, false, true, true],
			'expand a built-in section' => [Constants::LABEL_TYPE_OWNED, true, false, true],
			'unchanged' => [Constants::LABEL_TYPE_CUSTOM, true, true, false],
		];
	}

	#[DataProvider('dataSetLabelCollapsed')]
	public function testSetLabelCollapsed(string $type, bool $before, bool $collapsed, bool $saved): void {
		$label = self::label(4, 'Team', 0, $type);
		$label->setCollapsed($before);
		$label->resetUpdatedFields();
		$this->labelMapper->expects($this->once())
			->method('findByIdAndUser')
			->with(4, 'currentUser')
			->willReturn($label);
		$this->labelMapper->expects($saved ? $this->once() : $this->never())->method('update')->with($label);

		$this->assertSame($collapsed, $this->controller->setLabelCollapsed(4, $collapsed)->getData()['collapsed']);
	}

	public function testSetLabelCollapsedNotFound(): void {
		$this->labelMapper->method('findByIdAndUser')->willThrowException(new DoesNotExistException('not found'));
		$this->labelMapper->expects($this->never())->method('update');

		$this->expectException(OCSNotFoundException::class);
		$this->controller->setLabelCollapsed(9, true);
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
				self::read(3, 'Surveys'),
				self::read(2, 'Events'),
				self::read(1, 'Team'),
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
		$this->labelMapper->method('findByUser')->willReturn([
			self::label(1, 'Team'),
			self::label(2, 'Events'),
			self::label(3, 'favorites', 0, Constants::LABEL_TYPE_FAVORITES),
		]);
		$this->formLabelMapper->expects($this->once())
			->method('setLabels')
			->with('currentUser', 5, [1, 2]);

		$this->assertEquals(new DataResponse([1, 2]), $this->controller->setFormLabels(5, [2, '1', 2, 7, 3]));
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

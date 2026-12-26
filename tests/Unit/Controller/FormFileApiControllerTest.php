<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Controller;

use OCA\Forms\Constants;
use OCA\Forms\Controller\FormFileApiController;
use OCA\Forms\Db\Form;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Exception\NoSuchFormException;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormFileService;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class FormFileApiControllerTest extends TestCase {
	private FormFileService&MockObject $formFileService;
	private FormsService&MockObject $formsService;
	private ConfigService&MockObject $configService;
	private FormFileApiController $controller;

	public function setUp(): void {
		parent::setUp();

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('currentUser');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$this->formFileService = $this->createMock(FormFileService::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->configService = $this->createMock(ConfigService::class);

		$this->controller = new FormFileApiController('forms', $this->createMock(IRequest::class), $userSession, $this->formFileService, $this->formsService, $this->configService);
	}

	public function testExportForm(): void {
		$form = new Form();
		$this->formsService->expects($this->once())->method('getFormIfAllowed')->with(7, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formFileService->expects($this->once())->method('export')->with($form, 'currentUser', true, false, true)->willReturn('{}');
		$this->formFileService->method('getFileName')->with($form)->willReturn('Survey.form.json');

		$response = $this->controller->exportForm(7, confirmationMail: true, labels: true);

		$this->assertSame('{}', $response->render());
		$this->assertSame('attachment; filename=Survey.form.json', $response->getHeaders()['Content-Disposition']);
	}

	public function testExportFormNeedsEditPermission(): void {
		$this->formsService->method('getFormIfAllowed')->willThrowException(new NoSuchFormException('', Http::STATUS_FORBIDDEN));
		$this->formFileService->expects($this->never())->method('export');

		$this->expectException(NoSuchFormException::class);
		$this->controller->exportForm(7);
	}

	public function testImportForm(): void {
		$form = new Form();
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formFileService->expects($this->once())->method('import')->with('{}', 'currentUser', false, true, false)
			->willReturn(['form' => $form, 'labels' => [3], 'droppedKeys' => ['form.theme'], 'skippedLabels' => []]);
		$this->formsService->method('getForm')->with($form)->willReturn(['id' => 7]);

		$response = $this->controller->importForm('{}', datesAndAccess: true);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['form' => ['id' => 7], 'labels' => [3], 'droppedKeys' => ['form.theme'], 'skippedLabels' => []], $response->getData());
	}

	public function testImportFormRefusesInvalidFile(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formFileService->method('import')->willThrowException(new InvalidFormFileException('This is not a form file.'));

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('This is not a form file.');
		$this->controller->importForm('x');
	}

	public function testImportFormNeedsPermissionToCreateForms(): void {
		$this->configService->method('canCreateForms')->willReturn(false);
		$this->formFileService->expects($this->never())->method('import');

		$this->expectException(OCSForbiddenException::class);
		$this->controller->importForm('{}');
	}
}

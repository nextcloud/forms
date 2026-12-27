<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Command;

use OCA\Forms\Command\ListForms;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class ListFormsTest extends TestCase {
	private FormMapper&MockObject $forms;
	private SubmissionMapper&MockObject $submissions;
	private ShareMapper&MockObject $shares;
	private IUserManager&MockObject $users;
	private CommandTester $tester;

	protected function setUp(): void {
		parent::setUp();
		$this->forms = $this->createMock(FormMapper::class);
		$this->submissions = $this->createMock(SubmissionMapper::class);
		$this->shares = $this->createMock(ShareMapper::class);
		$this->users = $this->createMock(IUserManager::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$formsService = $this->getMockBuilder(FormsService::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
		$this->tester = new CommandTester(new ListForms($this->forms, $this->submissions, $this->shares, $this->users, $time, $formsService));
	}

	private function form(int $id, array $params = []): Form {
		return Form::fromParams(array_merge([
			'id' => $id,
			'title' => 'Form',
			'ownerId' => 'alice',
			'accessEnum' => Constants::FORM_ACCESS_NOPUBLICSHARE,
			'state' => Constants::FORM_STATE_ACTIVE,
			'opens' => 0,
			'expires' => 0,
			'lastUpdated' => 1000,
			'maxSubmissions' => null,
		], $params));
	}

	public function testJsonOutputAndFilters(): void {
		$form = $this->form(7, [
			'title' => 'A <info>title</info>',
			'teamId' => 'team1',
			'state' => Constants::FORM_STATE_CLOSED,
			'accessEnum' => Constants::FORM_ACCESS_SHOWTOALLUSERS,
			'maxSubmissions' => 2,
			'deletedAt' => 900,
		]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->users->method('get')->with('Alice')->willReturn($user);
		$this->forms->expects($this->once())->method('findForListing')->with('alice', 'title', true, 0, 500, [Constants::FORM_STATE_ACTIVE, Constants::FORM_STATE_CLOSED])->willReturn([$form]);
		$this->submissions->method('countSubmissionsByForms')->with([7])->willReturn([7 => 2]);
		$this->shares->method('countSharesByForms')->with([7])->willReturn([7 => ['internal' => 2, 'public' => 1]]);

		$this->assertSame(0, $this->tester->execute([
			'--user' => 'Alice', '--title' => 'title', '--include-trashed' => true,
			'--state' => 'active,closed', '--format' => 'json',
		]));
		$this->assertSame([[
			'id' => 7,
			'title' => 'A <info>title</info>',
			'owner' => 'alice',
			'team' => 'team1',
			'state' => 'closed',
			'submissions' => 2,
			'internal_shares' => 2,
			'public_shares' => 1,
			'shared_to_all' => true,
			'shown_in_forms_list' => true,
			'trashed' => true,
			'last_changed' => date(DATE_ATOM, 1000),
		]], json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
	}

	public function testEffectiveStatesAndStateFilter(): void {
		$forms = [
			$this->form(1, ['opens' => 1000, 'expires' => 1000]),
			$this->form(2, ['state' => Constants::FORM_STATE_CLOSED]),
			$this->form(3, ['expires' => 999]),
			$this->form(4, ['opens' => 1001]),
			$this->form(5, ['maxSubmissions' => 2]),
			$this->form(6, ['state' => Constants::FORM_STATE_ARCHIVED, 'expires' => 999, 'maxSubmissions' => 1]),
			$this->form(7, ['maxSubmissions' => 2]),
			$this->form(8, ['expires' => null]),
		];
		$this->forms->method('findForListing')->willReturn($forms);
		$this->submissions->method('countSubmissionsByForms')->willReturn([5 => 2, 6 => 3, 7 => 1]);
		$this->shares->method('countSharesByForms')->willReturn([]);

		$this->assertSame(0, $this->tester->execute(['--state' => 'closed,archived', '--format' => 'json']));
		$rows = json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame([2, 3, 4, 5, 6], array_column($rows, 'id'));
		$this->assertSame(['closed', 'closed', 'closed', 'closed', 'archived'], array_column($rows, 'state'));
		$this->assertSame(0, $this->tester->execute(['--state' => 'active', '--format' => 'json']));
		$rows = json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame([1, 7, 8], array_column($rows, 'id'));
		$this->assertSame(['active', 'active', 'active'], array_column($rows, 'state'));
	}

	public function testDefaultTableEscapesMarkupAndShowsFalse(): void {
		$this->forms->method('findForListing')->with(null, null, false, 0, 500)->willReturn([$this->form(1, ['title' => '<info>title</info>'])]);
		$this->submissions->method('countSubmissionsByForms')->willReturn([]);
		$this->shares->method('countSharesByForms')->willReturn([]);

		$this->assertSame(0, $this->tester->execute([]));
		$this->assertStringContainsString('<info>title</info>', $this->tester->getDisplay());
		$this->assertStringContainsString('false', $this->tester->getDisplay());
	}

	#[TestWith(['active', [Constants::FORM_STATE_ACTIVE]])]
	#[TestWith(['closed', [Constants::FORM_STATE_ACTIVE, Constants::FORM_STATE_CLOSED]])]
	#[TestWith(['archived', [Constants::FORM_STATE_ARCHIVED]])]
	#[TestWith(['active,archived', [Constants::FORM_STATE_ACTIVE, Constants::FORM_STATE_ARCHIVED]])]
	public function testStateFilterNarrowsQueries(string $state, array $storedStates): void {
		$this->forms->expects($this->once())->method('findForListing')->with(null, null, false, 0, 500, $storedStates)->willReturn([
			$this->form(1),
			$this->form(2, ['expires' => 999]),
		]);
		$this->submissions->method('countSubmissionsByForms')->willReturn([]);
		$expectedIds = match ($state) {
			'active', 'active,archived' => [1],
			'closed' => [2],
			'archived' => [],
		};
		$this->shares->expects($this->once())->method('countSharesByForms')->with($expectedIds)->willReturn([]);
		$this->assertSame(0, $this->tester->execute(['--state' => $state, '--format' => 'json']));
		$this->assertSame($expectedIds, array_column(json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR), 'id'));
	}

	public function testCsvAndDefaultJsonFile(): void {
		$path = \OCP\Server::get(ITempManager::class)->getTemporaryFile('.json');
		$this->forms->method('findForListing')->willReturn([$this->form(1, ['title' => "Müller, \"title\"\nnext"])]);
		$this->submissions->method('countSubmissionsByForms')->willReturn([]);
		$this->shares->method('countSharesByForms')->willReturn([]);

		$this->assertSame(0, $this->tester->execute(['--format' => 'csv']));
		$this->assertStringStartsWith('id,title,owner,team,state,', $this->tester->getDisplay());
		$stream = fopen('php://temp', 'w+');
		fwrite($stream, $this->tester->getDisplay());
		rewind($stream);
		$headers = fgetcsv($stream, 0, ',', '"', '');
		$values = fgetcsv($stream, 0, ',', '"', '');
		fclose($stream);
		$this->assertSame('title', $headers[1]);
		$this->assertSame('Müller, "title"next', $values[1]);
		$this->assertSame('', $values[3]);
		$this->assertSame('false', $values[8]);

		$this->assertSame(0, $this->tester->execute(['--output' => $path]));
		$this->assertSame("Exported 1 form\n", $this->tester->getDisplay());
		$this->assertSame("Müller, \"title\"\nnext", json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)[0]['title']);
		$this->assertSame(0, $this->tester->execute(['--output' => $path, '--format' => 'csv']));
		$this->assertSame("Exported 1 form\n", $this->tester->getDisplay());
		$this->assertStringStartsWith("\xEF\xBB\xBF" . 'id,title,owner,team,state,', file_get_contents($path));
		$this->assertStringContainsString('Müller', file_get_contents($path));
	}

	public function testEmptyFileExportIsConfirmed(): void {
		$path = \OCP\Server::get(ITempManager::class)->getTemporaryFile('.json');
		$this->forms->method('findForListing')->willReturn([]);
		$this->assertSame(0, $this->tester->execute(['--output' => $path]));
		$this->assertSame("Exported 0 forms\n", $this->tester->getDisplay());
		$this->assertSame("[]\n", file_get_contents($path));
	}

	#[TestWith([['--state' => 'active,']])]
	#[TestWith([['--state' => 'unknown']])]
	#[TestWith([['--format' => 'xml']])]
	#[TestWith([['--output' => 'relative.json']])]
	public function testInvalidOptionsFailBeforeQuery(array $options): void {
		$this->users->method('get')->willReturn(null);
		$this->forms->expects($this->never())->method('findForListing');
		$this->assertSame(1, $this->tester->execute($options));
		$this->assertNotSame('', $this->tester->getDisplay());
	}

	public function testCannotWriteFile(): void {
		$this->forms->method('findForListing')->willReturn([]);
		$this->submissions->method('countSubmissionsByForms')->willReturn([]);
		$this->shares->method('countSharesByForms')->willReturn([]);
		$this->assertSame(1, $this->tester->execute(['--output' => '/missing/folder/forms.json']));
		$this->assertStringContainsString('Cannot write', $this->tester->getDisplay());
	}

	public function testUnknownOwnerWithFormsCanBeListed(): void {
		$form = $this->form(1, ['ownerId' => 'former', 'lastUpdated' => 0]);
		$this->users->method('get')->with('former')->willReturn(null);
		$this->forms->expects($this->exactly(2))->method('findForListing')->willReturnCallback(
			static fn (?string $owner, ?string $title, bool $trashed, int $after, int $limit) => match ([$owner, $title, $trashed, $after, $limit]) {
				['former', null, true, 0, 1], ['former', null, false, 0, 500] => [$form],
			},
		);
		$this->submissions->method('countSubmissionsByForms')->willReturn([]);
		$this->shares->method('countSharesByForms')->willReturn([]);

		$this->assertSame(0, $this->tester->execute(['--user' => 'former', '--format' => 'json']));
		$rows = json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame('former', $rows[0]['owner']);
		$this->assertSame('', $rows[0]['last_changed']);
	}

	public function testUnknownOwnerWithoutFormsFails(): void {
		$this->users->method('get')->willReturn(null);
		$this->forms->method('findForListing')->with('missing', null, true, 0, 1)->willReturn([]);
		$this->assertSame(1, $this->tester->execute(['--user' => 'missing']));
		$this->assertStringContainsString('Owner not found', $this->tester->getDisplay());
	}

	public function testBatchesDoNotStopWhenFilteredOut(): void {
		$batch = [];
		for ($id = 1; $id <= 500; $id++) {
			$batch[] = $this->form($id, ['state' => Constants::FORM_STATE_CLOSED]);
		}
		$this->forms->method('findForListing')->willReturnCallback(
			fn (?string $owner, ?string $title, bool $trashed, int $after, int $limit) => match ($after) {
				0 => $batch,
				500 => [$this->form(501)],
			},
		);
		$this->submissions->method('countSubmissionsByForms')->willReturn([]);
		$this->shares->method('countSharesByForms')->willReturn([]);
		$this->assertSame(0, $this->tester->execute(['--state' => 'active', '--format' => 'json']));
		$this->assertSame([501], array_column(json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR), 'id'));
	}

	public function testControlAndFormulaCharactersInOutput(): void {
		$path = \OCP\Server::get(ITempManager::class)->getTemporaryFile('.csv');
		$this->forms->method('findForListing')->willReturn([$this->form(1, [
			'title' => "\x1b=title\u{202E}\nnext",
			'ownerId' => "\x1b@owner",
		])]);
		$this->submissions->method('countSubmissionsByForms')->willReturn([]);
		$this->shares->method('countSharesByForms')->willReturn([]);

		$this->assertSame(0, $this->tester->execute([]));
		$this->assertStringNotContainsString("\x1b", $this->tester->getDisplay());
		$this->assertStringNotContainsString("\u{202E}", $this->tester->getDisplay());
		$this->assertSame(0, $this->tester->execute(['--format' => 'csv']));
		$this->assertStringContainsString("'=title", $this->tester->getDisplay());
		$this->assertStringContainsString("'@owner", $this->tester->getDisplay());
		$this->assertStringNotContainsString("\x1b", $this->tester->getDisplay());
		$this->assertSame(0, $this->tester->execute(['--format' => 'json']));
		$rows = json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame("\x1b=title\u{202E}\nnext", $rows[0]['title']);
		$this->assertSame("\x1b@owner", $rows[0]['owner']);
		$this->assertSame(0, $this->tester->execute(['--format' => 'csv', '--output' => $path]));
		$this->assertStringContainsString("'\x1b=title", file_get_contents($path));
		$this->assertStringContainsString("'\x1b@owner", file_get_contents($path));
		$this->assertSame(0, $this->tester->execute(['--output' => $path]));
		$rows = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame("\x1b=title\u{202E}\nnext", $rows[0]['title']);
		$this->assertSame("\x1b@owner", $rows[0]['owner']);
	}

	public function testInvalidUtf8IsReported(): void {
		$this->forms->method('findForListing')->willReturn([$this->form(1, ['title' => "\xFF"])]);
		$this->submissions->method('countSubmissionsByForms')->willReturn([]);
		$this->shares->method('countSharesByForms')->willReturn([]);
		$this->assertSame(1, $this->tester->execute(['--format' => 'json']));
		$this->assertStringContainsString('Cannot format forms', $this->tester->getDisplay());
	}
}

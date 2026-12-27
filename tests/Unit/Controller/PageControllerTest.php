<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Controller;

use OCA\Forms\Constants;
use OCA\Forms\Controller\PageController;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\HeaderImageService;
use OCA\Forms\Service\SubmissionService;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\IAccountProperty;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Comments\ICommentsManager;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class PageControllerTest extends TestCase {

	private PageController $pageController;
	private IRequest|MockObject $request;
	private FormMapper|MockObject $formMapper;
	private ConfigService|MockObject $configService;
	private FormsService|MockObject $formsService;
	private HeaderImageService|MockObject $headerImageService;
	private IAccountManager|MockObject $accountManager;
	private IInitialState|MockObject $initialState;
	private ICommentsManager|MockObject $commentsManager;
	private IL10N|MockObject $l10n;
	private IURLGenerator|MockObject $urlGenerator;
	private IUserManager|MockObject $userManager;
	private IUserSession|MockObject $userSession;
	private IUserConfig|MockObject $userConfig;
	private SubmissionService|MockObject $submissionService;
	private CirclesService|MockObject $circlesService;

	public function setUp(): void {
		parent::setUp();
		$this->submissionService = $this->createMock(SubmissionService::class);
		$this->circlesService = $this->createMock(CirclesService::class);

		$this->request = $this->createMock(IRequest::class);
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->headerImageService = $this->createMock(HeaderImageService::class);
		$this->accountManager = $this->createMock(IAccountManager::class);
		$this->initialState = $this->createMock(IInitialState::class);
		$this->commentsManager = $this->createMock(ICommentsManager::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userConfig = $this->createMock(IUserConfig::class);

		$this->pageController = new PageController(
			'forms',
			$this->request,
			$this->formMapper,
			$this->configService,
			$this->formsService,
			$this->headerImageService,
			$this->accountManager,
			$this->initialState,
			$this->commentsManager,
			$this->l10n,
			$this->urlGenerator,
			$this->userManager,
			$this->userSession,
			$this->userConfig,
			$this->submissionService,
			$this->circlesService,
		);
	}

	public function testIndexProvidesLabelLimits() {
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$this->pageController->index();

		$this->assertSame([
			'perUser' => Constants::MAX_LABELS_PER_USER,
			'perForm' => Constants::MAX_LABELS_PER_FORM,
		], $initialStates['maxLabels']);
		$this->assertSame(Constants::MAX_TEMPLATES, $initialStates['maxTemplates']);
	}

	public static function dataPublicOwnerName(): array {
		return [
			'public name' => [null, IAccountManager::SCOPE_LOCAL, 'Shared by Jane'],
			'private name' => [null, IAccountManager::SCOPE_PRIVATE, ''],
			'team' => ['team1', IAccountManager::SCOPE_LOCAL, 'Shared by Marketing'],
			'team without a name' => ['team2', IAccountManager::SCOPE_LOCAL, ''],
		];
	}

	#[DataProvider('dataPublicOwnerName')]
	public function testPublicPageNamesTheOwner(?string $teamId, string $scope, string $expected): void {
		$this->l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$this->userSession->method('isLoggedIn')->willReturn(false);
		$this->circlesService->method('getTeamName')->willReturnCallback(static fn (string $teamId): ?string => $teamId === 'team1' ? 'Marketing' : null);
		$this->userManager->method('get')->willReturn($this->createMock(IUser::class));
		$name = $this->createMock(IAccountProperty::class);
		$name->method('getScope')->willReturn($scope);
		$name->method('getValue')->willReturn('Jane');
		$account = $this->createMock(IAccount::class);
		$account->method('getProperty')->willReturn($name);
		$this->accountManager->method('getAccount')->willReturn($account);

		$response = self::invokePrivate($this->pageController, 'provideTemplate', ['main', Form::fromParams(['title' => 'Survey', 'ownerId' => 'jane', 'teamId' => $teamId])]);
		$this->assertSame($expected, $response->getHeaderDetails());
	}

	public function testIndexProvidesViewPreferences(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);
		$this->userConfig->method('getValueString')->willReturnMap([
			['alice', 'forms', Constants::USER_CONFIG_GRID_VIEW, '0', false, '1'],
			['alice', 'forms', Constants::USER_CONFIG_HIDE_TEMPLATES, '0', false, '0'],
		]);
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$this->pageController->index();

		$this->assertTrue($initialStates['gridView']);
		$this->assertFalse($initialStates['hideTemplates']);
	}

	public function testListViewLoadsNoForm(): void {
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});
		$this->formMapper->expects($this->never())->method('findByHash');

		$this->pageController->listView();

		$this->assertArrayNotHasKey('formId', $initialStates);
	}

	public function testSetEmbeddedCSP() {
		/** @var MockObject */
		$response = $this->createMock(TemplateResponse::class);
		$response->expects($this->once())->method('addHeader')->with('X-Frame-Options', 'ALLOW');
		$response->expects($this->once())
			->method('setContentSecurityPolicy')
			->with(self::callback(fn (ContentSecurityPolicy $csp): bool => preg_match('/frame-ancestors[^;]* \*[ ;]/', $csp->buildPolicy()) !== false));
		TestCase::invokePrivate($this->pageController, 'setEmbeddedCSP', [$response]);
	}

	public function testEmbeddedCSPAllowsVideoPlayers() {
		$response = new TemplateResponse('forms', 'main');
		TestCase::invokePrivate($this->pageController, 'setEmbeddedCSP', [$response]);

		$policy = $response->getContentSecurityPolicy()->buildPolicy();
		$this->assertMatchesRegularExpression('/frame-ancestors[^;]* \*/', $policy);
		foreach (Constants::VIDEO_PLAYER_ORIGINS as $origin) {
			$this->assertMatchesRegularExpression('/frame-src[^;]* ' . preg_quote($origin, '/') . '/', $policy);
		}
	}

	public function testPublicSubmitViewAllowsVideoPlayers() {
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('hasFormExpired')->willReturn(false);
		$this->formsService->method('hasFormOpened')->with($form)->willReturn(true);
		$this->formsService->method('getPublicForm')->willReturn(['questions' => []]);
		$this->userSession->method('isLoggedIn')->willReturn(true);

		/** @var TemplateResponse $response */
		$response = TestCase::invokePrivate($this->pageController, 'createPublicSubmitView', [$form, 'hash']);

		$policy = $response->getContentSecurityPolicy()->buildPolicy();
		foreach (Constants::VIDEO_PLAYER_ORIGINS as $origin) {
			$this->assertMatchesRegularExpression('/frame-src[^;]* ' . preg_quote($origin, '/') . '/', $policy);
		}
	}

	/**
	 * Render the public submit view of the form
	 *
	 * @return array<string, mixed> the provided initial states
	 */
	private function createPublicSubmitView(Form $form, array $readOnlyAnswers = [], string $summaryUrl = ''): array {
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		TestCase::invokePrivate($this->pageController, 'createPublicSubmitView', [$form, 'hash', $summaryUrl, false, $readOnlyAnswers]);
		return $initialStates;
	}

	public function testPublicSubmitViewOfNotYetOpenedForm() {
		$form = new Form();
		$form->setOpens(1700000000);
		$this->formsService->method('hasFormExpired')->willReturn(false);
		$this->formsService->method('hasFormOpened')->with($form)->willReturn(false);
		$this->formsService->expects($this->never())->method('getPublicForm');
		$this->userSession->method('isLoggedIn')->willReturn(true);

		$initialStates = $this->createPublicSubmitView($form);

		$this->assertSame([
			'opens' => 1700000000,
			'renderAs' => Constants::EMPTY_NOTYETOPEN,
		], $initialStates);
	}

	public function testPublicSubmitViewOfOpenedForm() {
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('hasFormExpired')->willReturn(false);
		$this->formsService->method('hasFormOpened')->with($form)->willReturn(true);
		$this->formsService->expects($this->once())
			->method('getPublicForm')
			->with($form)
			->willReturn(['questions' => []]);
		$this->userSession->method('isLoggedIn')->willReturn(true);

		$initialStates = $this->createPublicSubmitView($form);

		$this->assertArrayHasKey('form', $initialStates);
		$this->assertArrayNotHasKey('renderAs', $initialStates);
	}

	public static function dataPublicSubmitViewReadOnlyAnswers(): array {
		return [
			'valid' => [[], false, ['readOnlyAnswers' => [1 => ['A']], 'summaryUrl' => '/s/hash/summary']],
			'invalid' => [[1], false, ['summaryUrl' => '/s/hash/summary', 'renderAs' => Constants::EMPTY_UNAVAILABLE]],
			'invalid after the last response' => [[1], true, ['readOnlyAnswers' => [1 => ['A']], 'summaryUrl' => '/s/hash/summary']],
		];
	}

	#[DataProvider('dataPublicSubmitViewReadOnlyAnswers')]
	public function testPublicSubmitViewReadOnlyAnswers(array $invalid, bool $isMaxSubmissionsReached, array $expected) {
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('hasFormExpired')->willReturn(false);
		$this->formsService->method('hasFormOpened')->willReturn(true);
		$this->formsService->method('getPublicForm')->willReturn(['questions' => [['id' => 1]], 'isMaxSubmissionsReached' => $isMaxSubmissionsReached]);
		$this->submissionService->method('getInvalidReadOnlyAnswers')->with([['id' => 1]], [1 => ['A']], 5)->willReturn($invalid);
		$this->userSession->method('isLoggedIn')->willReturn(true);

		$initialStates = $this->createPublicSubmitView($form, [1 => ['A'], 9 => ['of a deleted question']], '/s/hash/summary');

		$this->assertSame($expected, array_intersect_key($initialStates, ['readOnlyAnswers' => 0, 'summaryUrl' => 0, 'renderAs' => 0]));
	}

	public function testPublicSubmitViewOfExpiredFormLinksToSummary() {
		$form = new Form();
		$this->formsService->method('hasFormExpired')->willReturn(true);
		$this->userSession->method('isLoggedIn')->willReturn(true);
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		TestCase::invokePrivate($this->pageController, 'createPublicSubmitView', [$form, 'hash', '/s/hash/summary']);

		$this->assertSame([
			'summaryUrl' => '/s/hash/summary',
			'renderAs' => Constants::EMPTY_EXPIRED,
		], $initialStates);
	}

	public function testPublicSubmitViewLinksSummary() {
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('hasFormExpired')->willReturn(false);
		$this->formsService->method('hasFormOpened')->willReturn(true);
		$this->formsService->method('getPublicForm')->willReturn(['questions' => []]);
		$this->userSession->method('isLoggedIn')->willReturn(true);
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		TestCase::invokePrivate($this->pageController, 'createPublicSubmitView', [$form, 'hash', '/s/hash/summary', true]);

		$this->assertSame('/s/hash/summary', $initialStates['summaryUrl']);
		$this->assertTrue($initialStates['showsResponses']);
	}

	public static function dataPublicSummaryViewNotFound(): array {
		return [
			'unknown token' => [null],
			'no summary permission' => [[Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED]],
		];
	}

	#[DataProvider('dataPublicSummaryViewNotFound')]
	public function testPublicSummaryViewNotFound(?array $permissions) {
		if ($permissions === null) {
			$this->formsService->method('getPublicShare')->willThrowException(new DoesNotExistException('not found'));
		} else {
			$share = new Share();
			$share->setFormId(5);
			$share->setPermissions($permissions);
			$this->formsService->method('getPublicShare')->willReturn($share);
		}
		$this->formsService->expects($this->never())->method('getPublicForm');
		$this->userSession->method('isLoggedIn')->willReturn(true);

		$response = $this->pageController->publicSummaryView('abcdefghijklmnop');

		$this->assertTrue($response->isThrottled());
	}

	public static function dataPublicLinkViewHeaderImageVersions(): array {
		return [
			'library image' => [['library' => 'team.png', 'alt' => ''], ['team.png' => 'a1']],
			'shared image' => [['url' => 'https://example.com/s/abc', 'alt' => ''], []],
			'no image' => [null, []],
		];
	}

	#[DataProvider('dataPublicLinkViewHeaderImageVersions')]
	public function testPublicLinkViewGivesOnlyTheVersionOfTheImageOfTheForm(?array $headerImage, array $versions) {
		$share = new Share();
		$share->setFormId(5);
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);
		$form = new Form();
		$form->setId(5);
		$form->setHeaderImage($headerImage);
		$this->formsService->method('getPublicShare')->with('abcdefghijklmnop')->willReturn($share);
		$this->formMapper->method('findById')->with(5)->willReturn($form);
		$this->formsService->method('hasFormExpired')->willReturn(false);
		$this->formsService->method('hasFormOpened')->willReturn(true);
		$this->formsService->method('getPublicForm')->willReturn(['questions' => []]);
		$this->headerImageService->method('getVersions')->with(true)->willReturn(['team.png' => 'a1', 'hidden.png' => 'b2']);
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$this->pageController->publicLinkView('abcdefghijklmnop');

		$this->assertSame($versions, $initialStates['headerImageVersions']);
	}

	public static function dataPublicLinkViewSummaryUrl(): array {
		return [
			'summary permission' => [[Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY], '/apps/forms/s/abcdefghijklmnop/summary'],
			'no summary permission' => [[Constants::PERMISSION_SUBMIT], ''],
		];
	}

	#[DataProvider('dataPublicLinkViewSummaryUrl')]
	public function testPublicLinkViewSummaryUrl(array $permissions, string $summaryUrl) {
		$share = new Share();
		$share->setFormId(5);
		$share->setPermissions($permissions);
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('getPublicShare')->with('abcdefghijklmnop')->willReturn($share);
		$this->formMapper->method('findById')->with(5)->willReturn($form);
		$this->formsService->method('hasFormExpired')->willReturn(false);
		$this->formsService->method('hasFormOpened')->willReturn(true);
		$this->formsService->method('getPublicForm')->willReturn(['questions' => []]);
		$this->userSession->method('isLoggedIn')->willReturn(true);
		$this->urlGenerator->method('linkToRoute')
			->with('forms.page.publicSummaryView', ['hash' => 'abcdefghijklmnop'])
			->willReturn('/apps/forms/s/abcdefghijklmnop/summary');
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$this->pageController->publicLinkView('abcdefghijklmnop');

		$this->assertSame($summaryUrl, $initialStates['summaryUrl']);
	}

	public function testPublicSummaryViewOfNotYetOpenedForm() {
		$share = new Share();
		$share->setFormId(5);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY]);
		$form = new Form();
		$form->setId(5);
		$form->setOpens(1700000000);
		$this->formsService->method('getPublicShare')->with('abcdefghijklmnop')->willReturn($share);
		$this->formMapper->method('findById')->with(5)->willReturn($form);
		$this->formsService->method('hasFormOpened')->with($form)->willReturn(false);
		$this->formsService->expects($this->never())->method('getPublicForm');
		$this->userSession->method('isLoggedIn')->willReturn(true);
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$this->pageController->publicSummaryView('abcdefghijklmnop');

		$this->assertSame([
			'opens' => 1700000000,
			'renderAs' => Constants::EMPTY_NOTYETOPEN,
		], $initialStates);
	}

	public function testPublicSummaryView() {
		$share = new Share();
		$share->setFormId(5);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY]);
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('getPublicShare')->with('abcdefghijklmnop')->willReturn($share);
		$this->formMapper->method('findById')->with(5)->willReturn($form);
		$this->formsService->method('hasFormOpened')->with($form)->willReturn(true);
		$this->formsService->expects($this->once())->method('getPublicForm')->with($form)->willReturn(['id' => 5]);
		$this->userSession->method('isLoggedIn')->willReturn(true);
		$this->urlGenerator->method('linkToRoute')
			->with('forms.page.publicLinkView', ['hash' => 'abcdefghijklmnop'])
			->willReturn('/apps/forms/s/abcdefghijklmnop');
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$response = $this->pageController->publicSummaryView('abcdefghijklmnop');

		$this->assertFalse($response->isThrottled());
		$this->assertSame(['id' => 5], $initialStates['form']);
		$this->assertSame('abcdefghijklmnop', $initialStates['shareHash']);
		$this->assertTrue($initialStates['isSummary']);
		$this->assertSame('/apps/forms/s/abcdefghijklmnop', $initialStates['formUrl']);
		$this->assertFalse($initialStates['showsResponses']);
		$this->assertArrayNotHasKey('isEmbedded', $initialStates);
	}

	public function testEmbeddedSummaryViewNotEmbeddable() {
		$share = new Share();
		$share->setFormId(5);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY]);
		$this->formsService->method('getPublicShare')->willReturn($share);
		$this->formsService->expects($this->never())->method('getPublicForm');
		$this->userSession->method('isLoggedIn')->willReturn(true);

		$response = $this->pageController->embeddedSummaryView('abcdefghijklmnop');

		$this->assertTrue($response->isThrottled());
		$this->assertDoesNotMatchRegularExpression('/frame-ancestors[^;]* \*/', $response->getContentSecurityPolicy()?->buildPolicy() ?? '');
	}

	public function testEmbeddedSummaryView() {
		$share = new Share();
		$share->setFormId(5);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED, Constants::PERMISSION_RESULTS_SUMMARY, Constants::PERMISSION_RESULTS_RESPONSES]);
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('getPublicShare')->with('abcdefghijklmnop')->willReturn($share);
		$this->formMapper->method('findById')->with(5)->willReturn($form);
		$this->formsService->method('hasFormOpened')->with($form)->willReturn(true);
		$this->formsService->method('getPublicForm')->willReturn(['id' => 5]);
		$this->userSession->method('isLoggedIn')->willReturn(true);
		$this->urlGenerator->method('linkToRoute')
			->with('forms.page.embeddedFormView', ['hash' => 'abcdefghijklmnop'])
			->willReturn('/apps/forms/embed/abcdefghijklmnop');
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$response = $this->pageController->embeddedSummaryView('abcdefghijklmnop');

		$this->assertSame(TemplateResponse::RENDER_AS_BASE, $response->getRenderAs());
		$this->assertMatchesRegularExpression('/frame-ancestors[^;]* \*/', $response->getContentSecurityPolicy()->buildPolicy());
		$this->assertTrue($initialStates['isSummary']);
		$this->assertTrue($initialStates['isEmbedded']);
		$this->assertTrue($initialStates['showsResponses']);
		$this->assertSame('/apps/forms/embed/abcdefghijklmnop', $initialStates['formUrl']);
	}

	public static function dataEmbeddedFormViewSummaryUrl(): array {
		return [
			'summary permission' => [[Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED, Constants::PERMISSION_RESULTS_SUMMARY], '/apps/forms/embed/abcdefghijklmnop/summary'],
			'no summary permission' => [[Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED], ''],
		];
	}

	#[DataProvider('dataEmbeddedFormViewSummaryUrl')]
	public function testEmbeddedFormViewSummaryUrl(array $permissions, string $summaryUrl) {
		$share = new Share();
		$share->setFormId(5);
		$share->setPermissions($permissions);
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('getPublicShare')->willReturn($share);
		$this->formMapper->method('findById')->with(5)->willReturn($form);
		$this->formsService->method('hasFormExpired')->willReturn(false);
		$this->formsService->method('hasFormOpened')->willReturn(true);
		$this->formsService->method('getPublicForm')->willReturn(['questions' => []]);
		$this->userSession->method('isLoggedIn')->willReturn(true);
		$this->urlGenerator->expects($summaryUrl === '' ? $this->never() : $this->once())
			->method('linkToRoute')
			->with('forms.page.embeddedSummaryView', ['hash' => 'abcdefghijklmnop'])
			->willReturn('/apps/forms/embed/abcdefghijklmnop/summary');
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$this->pageController->embeddedFormView('abcdefghijklmnop');

		$this->assertSame($summaryUrl, $initialStates['summaryUrl']);
		$this->assertFalse($initialStates['showsResponses']);
	}

	public static function dataPublicViewsLinkSharingDisabled(): array {
		return [
			'link' => ['publicLinkView'],
			'summary' => ['publicSummaryView'],
			'embedded summary' => ['embeddedSummaryView'],
			'embed' => ['embeddedFormView'],
		];
	}

	#[DataProvider('dataPublicViewsLinkSharingDisabled')]
	public function testPublicViewsLinkSharingDisabled(string $view) {
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('getPublicShare')->willThrowException(new DoesNotExistException('Sharing by link is disabled'));
		$this->formMapper->method('findById')->willReturn($form);
		$this->formsService->expects($this->never())->method('getPublicForm');

		$response = $this->pageController->$view('abcdefghijklmnop');

		$this->assertTrue($response->isThrottled());
	}

	private function mockTrashedSharedForm(bool $loggedIn, bool $canEdit): void {
		$share = new Share();
		$share->setFormId(5);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED, Constants::PERMISSION_RESULTS_SUMMARY]);
		$form = new Form();
		$form->setId(5);
		$form->setHash('formhashformhash');
		$form->setDeletedAt(1000);
		$this->formsService->method('getPublicShare')->with('abcdefghijklmnop')->willReturn($share);
		$this->formMapper->method('findById')
			->willReturnCallback(fn (int $id, bool $includeTrashed = false): Form => $includeTrashed
				? $form
				: throw new DoesNotExistException('Form is in the trash'));
		$this->formsService->method('canEditForm')->with($form)->willReturn($canEdit);
		$this->formsService->method('getPermanentDeletionTime')->with($form)->willReturn(1000 + 30 * 86400);
		$this->formsService->expects($this->never())->method('getPublicForm');
		$this->userSession->method('isLoggedIn')->willReturn($loggedIn);
		$this->urlGenerator->method('linkToRoute')
			->with('forms.page.views', ['hash' => 'formhashformhash', 'view' => 'submit'])
			->willReturn('/apps/forms/formhashformhash/submit');
	}

	public static function dataTrashedSharedFormViews(): array {
		return [
			'link' => ['publicLinkView'],
			'embedded' => ['embeddedFormView'],
			'summary' => ['publicSummaryView'],
			'embedded summary' => ['embeddedSummaryView'],
		];
	}

	#[DataProvider('dataTrashedSharedFormViews')]
	public function testTrashedSharedFormShowsNoticeToEditors(string $view): void {
		$this->mockTrashedSharedForm(true, true);
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$response = $this->pageController->$view('abcdefghijklmnop');

		$this->assertFalse($response->isThrottled());
		$this->assertSame([
			'deletedPermanentlyAfter' => 1000 + 30 * 86400,
			'formUrl' => '/apps/forms/formhashformhash/submit',
			'renderAs' => Constants::EMPTY_TRASHED,
		], $initialStates);
	}

	#[DataProvider('dataTrashedSharedFormViews')]
	public function testTrashedSharedFormIsNotFoundForOthers(string $view): void {
		$this->mockTrashedSharedForm(true, false);
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$response = $this->pageController->$view('abcdefghijklmnop');

		$this->assertTrue($response->isThrottled());
		$this->assertSame(['renderAs' => Constants::EMPTY_NOTFOUND], $initialStates);
	}

	#[DataProvider('dataTrashedSharedFormViews')]
	public function testTrashedSharedFormIsNotFoundWhenLoggedOut(string $view): void {
		$this->mockTrashedSharedForm(false, false);
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$response = $this->pageController->$view('abcdefghijklmnop');

		$this->assertTrue($response->isThrottled());
		$this->assertSame(['renderAs' => Constants::EMPTY_NOTFOUND], $initialStates);
	}

	#[DataProvider('dataTrashedSharedFormViews')]
	public function testSharedFormGoneIsNotFound(string $view): void {
		$share = new Share();
		$share->setFormId(5);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED, Constants::PERMISSION_RESULTS_SUMMARY]);
		$this->formsService->method('getPublicShare')->with('abcdefghijklmnop')->willReturn($share);
		$this->formMapper->method('findById')->willThrowException(new DoesNotExistException('Form gone'));
		$this->formsService->expects($this->never())->method('canEditForm');
		$this->userSession->method('isLoggedIn')->willReturn(true);
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$response = $this->pageController->$view('abcdefghijklmnop');

		$this->assertTrue($response->isThrottled());
		$this->assertSame(['renderAs' => Constants::EMPTY_NOTFOUND], $initialStates);
	}

	public static function dataIndexWithTrashedForm(): array {
		return [
			'editor' => [true, 5],
			'other user' => [false, 'invalid'],
		];
	}

	#[DataProvider('dataIndexWithTrashedForm')]
	public function testIndexWithTrashedForm(bool $canEdit, int|string $formId): void {
		$form = new Form();
		$form->setId(5);
		$form->setDeletedAt(1000);
		$this->formMapper->method('findByHash')->with('formhashformhash', true)->willReturn($form);
		$this->formsService->method('canEditForm')->with($form)->willReturn($canEdit);
		$initialStates = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use (&$initialStates): void {
				$initialStates[$key] = $value;
			});

		$this->pageController->index('formhashformhash');

		$this->assertSame($formId, $initialStates['formId']);
	}
}

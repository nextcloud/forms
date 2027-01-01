<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\HeaderImageService;
use OCA\Forms\Service\SubmissionService;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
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
use OCP\Util;

#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class PageController extends Controller {
	private const TEMPLATE_MAIN = 'main';

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly FormMapper $formMapper,
		private readonly ConfigService $configService,
		private readonly FormsService $formsService,
		private readonly HeaderImageService $headerImageService,
		private readonly IAccountManager $accountManager,
		private readonly IInitialState $initialState,
		private readonly ICommentsManager $commentsManager,
		private readonly IL10N $l10n,
		private readonly IUrlGenerator $urlGenerator,
		private readonly IUserManager $userManager,
		private readonly IUserSession $userSession,
		private readonly IUserConfig $userConfig,
		private readonly SubmissionService $submissionService,
		private readonly CirclesService $circlesService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @return TemplateResponse
	 */
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(?string $hash = null): TemplateResponse {
		// Ensure the Comments client is available and load comments resources
		$this->commentsManager->load();
		Util::addScript($this->appName, 'forms-main', 'comments');
		Util::addStyle($this->appName, 'forms');
		Util::addStyle($this->appName, 'forms-style');
		$this->insertHeaderOnIos();
		$this->initialState->provideInitialState('maxStringLengths', Constants::MAX_STRING_LENGTHS);
		$this->initialState->provideInitialState('maxLabels', [
			'perUser' => Constants::MAX_LABELS_PER_USER,
			'perForm' => Constants::MAX_LABELS_PER_FORM,
		]);
		$this->initialState->provideInitialState('maxTemplates', Constants::MAX_TEMPLATES);
		$this->initialState->provideInitialState('appConfig', $this->configService->getAppConfig());
		$this->initialState->provideInitialState('headerImageVersions', $this->headerImageService->getVersions(true));
		$userId = $this->userSession->getUser()?->getUID() ?? '';
		$this->initialState->provideInitialState('teamForms', $this->circlesService->getTeamsForForms($userId) !== []);
		$this->initialState->provideInitialState('gridView', $this->userConfig->getValueString(
			$userId, $this->appName, Constants::USER_CONFIG_GRID_VIEW, '0') === '1');
		$this->initialState->provideInitialState('hideTemplates', $this->userConfig->getValueString(
			$userId, $this->appName, Constants::USER_CONFIG_HIDE_TEMPLATES, '0') === '1');

		if (isset($hash)) {
			try {
				$form = $this->formMapper->findByHash($hash, true);
				if ($form->getDeletedAt() !== null && !$this->formsService->canEditForm($form)) {
					throw new DoesNotExistException('Form is in the trash');
				}
				$this->initialState->provideInitialState('formId', $form->id);
			} catch (DoesNotExistException) {
				// Provide null to indicate no form was found
				$this->initialState->provideInitialState('formId', 'invalid');
			}
		}

		$response = new TemplateResponse($this->appName, self::TEMPLATE_MAIN, [
			'id-app-content' => '#app-content-vue',
			'id-app-navigation' => '#app-navigation-vue',
		]);
		$response->setContentSecurityPolicy($this->createPolicy());

		return $response;
	}

	/**
	 * The list of archived forms, of the user's labels or of forms in the trash
	 *
	 * @return TemplateResponse
	 */
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[FrontpageRoute(verb: 'GET', url: '/{list}', requirements: ['list' => 'archived|labels|trash'])]
	public function listView(): TemplateResponse {
		return $this->index();
	}

	/**
	 * @return TemplateResponse
	 */
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[FrontpageRoute(verb: 'GET', url: '/{hash}/{view}', requirements: ['hash' => '[a-zA-Z0-9]{16,}'])]
	public function views(string $hash): TemplateResponse {
		return $this->index($hash);
	}

	/**
	 * @return TemplateResponse
	 */
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[FrontpageRoute(verb: 'GET', url: '/{hash}/results/{view}', requirements: ['hash' => '[a-zA-Z0-9]{16,}'])]
	public function resultsViews(string $hash): TemplateResponse {
		return $this->index($hash);
	}

	/**
	 * @return TemplateResponse
	 */
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[FrontpageRoute(verb: 'GET', url: '/{hash}/submit/{submissionId}', requirements: ['hash' => '[a-zA-Z0-9]{16,}', 'submissionId' => '\d+'])]
	public function submitViewWithSubmission(string $hash, int $submissionId): TemplateResponse {
		return $this->index($hash);
	}

	/**
	 * @param string $hash
	 * @return RedirectResponse|TemplateResponse Redirect to login or internal view.
	 */
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[PublicPage()]
	#[FrontpageRoute(verb: 'GET', url: '/{hash}', requirements: ['hash' => '[a-zA-Z0-9]{16,}'])]
	public function internalLinkView(string $hash): Response {
		$internalView = $this->urlGenerator->linkToRoute('forms.page.views', ['hash' => $hash, 'view' => 'submit']);

		if ($this->userSession->isLoggedIn()) {
			// Redirect to internal Submit View
			return new RedirectResponse($internalView);
		}

		// Otherwise Redirect to login (& then internal view)
		return new RedirectResponse($this->urlGenerator->linkToRoute('core.login.showLoginForm', ['redirect_url' => $internalView]));
	}

	/**
	 * @param string $hash Public sharing hash.
	 * @return TemplateResponse Public template.
	 */
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[PublicPage()]
	#[BruteForceProtection(action: 'share')]
	#[FrontpageRoute(verb: 'GET', url: '/s/{hash}', requirements: ['hash' => Constants::PUBLIC_SHARE_HASH_REQUIREMENT])]
	public function publicLinkView(string $hash): Response {
		try {
			$share = $this->formsService->getPublicShare($hash);
		} catch (DoesNotExistException) {
			return $this->provideEmptyContent(Constants::EMPTY_NOTFOUND);
		}
		try {
			$form = $this->formMapper->findById($share->getFormId());
		} catch (DoesNotExistException) {
			return $this->provideNotFoundOrTrashed($share->getFormId());
		}

		$summaryUrl = in_array(Constants::PERMISSION_RESULTS_SUMMARY, $share->getPermissions(), true)
			? $this->urlGenerator->linkToRoute('forms.page.publicSummaryView', ['hash' => $hash])
			: '';
		$showsResponses = in_array(Constants::PERMISSION_RESULTS_RESPONSES, $share->getPermissions(), true);
		return $this->createPublicSubmitView($form, $hash, $summaryUrl, $showsResponses, $share->getReadOnlyAnswers());
	}

	/**
	 * @param string $hash Public sharing hash.
	 * @return Response Summary of the results, if the public share shows it.
	 */
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[PublicPage()]
	#[BruteForceProtection(action: 'share')]
	#[FrontpageRoute(verb: 'GET', url: '/s/{hash}/summary', requirements: ['hash' => Constants::PUBLIC_SHARE_HASH_REQUIREMENT])]
	public function publicSummaryView(string $hash): Response {
		return $this->createPublicSummaryView($hash, false);
	}

	/**
	 * @param string $hash Public sharing hash.
	 * @return Response Summary of the results for an iframe, if the public share is embeddable and shows it.
	 */
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[PublicPage()]
	#[BruteForceProtection(action: 'share')]
	#[FrontpageRoute(verb: 'GET', url: '/embed/{hash}/summary', requirements: ['hash' => Constants::PUBLIC_SHARE_HASH_REQUIREMENT])]
	public function embeddedSummaryView(string $hash): Response {
		return $this->createPublicSummaryView($hash, true);
	}

	/**
	 * @param string $hash
	 * @return Response
	 */
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[PublicPage()]
	#[BruteForceProtection(action: 'share')]
	#[FrontpageRoute(verb: 'GET', url: '/embed/{hash}', requirements: ['hash' => Constants::PUBLIC_SHARE_HASH_REQUIREMENT])]
	public function embeddedFormView(string $hash): Response {
		try {
			$share = $this->formsService->getPublicShare($hash);
			// Check if the form is allwed to be embedded
			if (!in_array(Constants::PERMISSION_EMBED, $share->getPermissions())) {
				throw new DoesNotExistException('Shared form not allowed to be embedded');
			}
		} catch (DoesNotExistException) {
			return $this->provideEmptyContent(Constants::EMPTY_NOTFOUND);
			// We do not handle the MultipleObjectsReturnedException as this will automatically result in a 500 error as expected
		}
		try {
			$form = $this->formMapper->findById($share->getFormId());
		} catch (DoesNotExistException) {
			return $this->provideNotFoundOrTrashed($share->getFormId());
		}

		Util::addStyle($this->appName, 'embedded');
		$summaryUrl = in_array(Constants::PERMISSION_RESULTS_SUMMARY, $share->getPermissions(), true)
			? $this->urlGenerator->linkToRoute('forms.page.embeddedSummaryView', ['hash' => $hash])
			: '';
		$showsResponses = in_array(Constants::PERMISSION_RESULTS_RESPONSES, $share->getPermissions(), true);
		$response = $this->createPublicSubmitView($form, $hash, $summaryUrl, $showsResponses, $share->getReadOnlyAnswers())
			->renderAs(TemplateResponse::RENDER_AS_BASE);

		$this->initialState->provideInitialState('isEmbedded', true);

		return $this->setEmbeddedCSP($response);
	}

	/**
	 * Create the page with the summary of the results of a public share, or an empty content page if the share does
	 * not exist, does not show the summary, is not embeddable for an embedded page, or the form has not opened yet
	 *
	 * @param string $hash Public sharing hash.
	 * @param bool $isEmbedded Whether the page is shown in an iframe
	 */
	protected function createPublicSummaryView(string $hash, bool $isEmbedded): TemplateResponse {
		try {
			$share = $this->formsService->getPublicShare($hash);
			if (!in_array(Constants::PERMISSION_RESULTS_SUMMARY, $share->getPermissions(), true)
				|| ($isEmbedded && !in_array(Constants::PERMISSION_EMBED, $share->getPermissions(), true))) {
				throw new DoesNotExistException('Shared form does not show the results summary');
			}
		} catch (DoesNotExistException) {
			return $this->provideEmptyContent(Constants::EMPTY_NOTFOUND);
		}
		try {
			$form = $this->formMapper->findById($share->getFormId());
		} catch (DoesNotExistException) {
			return $this->provideNotFoundOrTrashed($share->getFormId());
		}

		if ($this->formsService->hasFormOpened($form)) {
			Util::addStyle($this->appName, 'forms');
			Util::addScript($this->appName, 'forms-submit');

			$this->initialState->provideInitialState('form', $this->formsService->getPublicForm($form));
			$this->initialState->provideInitialState('isLoggedIn', $this->userSession->isLoggedIn());
			$this->initialState->provideInitialState('shareHash', $hash);
			$this->initialState->provideInitialState('isSummary', true);
			$this->initialState->provideInitialState('formUrl', $this->urlGenerator->linkToRoute($isEmbedded ? 'forms.page.embeddedFormView' : 'forms.page.publicLinkView', ['hash' => $hash]));
			$this->initialState->provideInitialState('showsResponses', in_array(Constants::PERMISSION_RESULTS_RESPONSES, $share->getPermissions(), true));
			$response = $this->provideTemplate(self::TEMPLATE_MAIN, $form, ['id-app-navigation' => null]);
			$response->setContentSecurityPolicy($this->createPolicy());
		} else {
			$this->initialState->provideInitialState('opens', $form->getOpens());
			$response = $this->provideEmptyContent(Constants::EMPTY_NOTYETOPEN, $form);
		}

		if (!$isEmbedded) {
			return $response;
		}

		Util::addStyle($this->appName, 'embedded');
		$this->initialState->provideInitialState('isEmbedded', true);
		return $this->setEmbeddedCSP($response->renderAs(TemplateResponse::RENDER_AS_BASE));
	}

	/**
	 * Create a TemplateResponse for a given public form
	 * This sets all needed headers, initial state, loads scripts and styles
	 *
	 * @param string $summaryUrl The link to the summary of the results, empty for none
	 * @param bool $showsResponses Whether the public share also shows the individual responses
	 * @param array<array> $readOnlyAnswers The read-only answers of the public share by question id, those to deleted questions are left out
	 */
	protected function createPublicSubmitView(Form $form, string $hash, string $summaryUrl = '', bool $showsResponses = false, array $readOnlyAnswers = []): TemplateResponse {
		// Has form expired
		if ($this->formsService->hasFormExpired($form)) {
			if ($summaryUrl !== '') {
				$this->initialState->provideInitialState('summaryUrl', $summaryUrl);
			}
			return $this->provideEmptyContent(Constants::EMPTY_EXPIRED, $form);
		}

		if (!$this->formsService->hasFormOpened($form)) {
			$this->initialState->provideInitialState('opens', $form->getOpens());
			return $this->provideEmptyContent(Constants::EMPTY_NOTYETOPEN, $form);
		}

		$publicForm = $this->formsService->getPublicForm($form);
		$readOnlyAnswers = array_intersect_key($readOnlyAnswers, array_flip(array_column($publicForm['questions'], 'id')));
		if (empty($publicForm['isMaxSubmissionsReached'])
			&& $this->submissionService->getInvalidReadOnlyAnswers($publicForm['questions'], $readOnlyAnswers, $form->getId()) !== []) {
			if ($summaryUrl !== '') {
				$this->initialState->provideInitialState('summaryUrl', $summaryUrl);
			}
			return $this->provideEmptyContent(Constants::EMPTY_UNAVAILABLE, $form);
		}

		$this->insertHeaderOnIos();

		// Inject style on all templates
		Util::addStyle($this->appName, 'forms');
		// Main Template to fill the form
		Util::addScript($this->appName, 'forms-submit');

		$this->initialState->provideInitialState('form', $publicForm);
		$this->initialState->provideInitialState('readOnlyAnswers', $readOnlyAnswers);
		$this->initialState->provideInitialState('isLoggedIn', $this->userSession->isLoggedIn());
		$this->initialState->provideInitialState('shareHash', $hash);
		$this->initialState->provideInitialState('maxStringLengths', Constants::MAX_STRING_LENGTHS);
		$this->initialState->provideInitialState('showsResponses', $showsResponses);
		$this->initialState->provideInitialState('summaryUrl', $summaryUrl);
		$library = $form->getHeaderImage()['library'] ?? null;
		$this->initialState->provideInitialState('headerImageVersions', is_string($library)
			? array_intersect_key($this->headerImageService->getVersions(true), [$library => true])
			: []);
		$response = $this->provideTemplate(self::TEMPLATE_MAIN, $form, ['id-app-navigation' => null]);
		$response->setContentSecurityPolicy($this->createPolicy());

		return $response;
	}

	/**
	 * Provide the page for a shared form that was not found: a notice for a form in the trash
	 * to its owner and users who may edit it, the page of a form that does not exist to everyone else
	 */
	protected function provideNotFoundOrTrashed(int $formId): TemplateResponse {
		if ($this->userSession->isLoggedIn()) {
			try {
				$form = $this->formMapper->findById($formId, true);
				if ($form->getDeletedAt() !== null && $this->formsService->canEditForm($form)) {
					$this->initialState->provideInitialState('deletedPermanentlyAfter', $this->formsService->getPermanentDeletionTime($form));
					$this->initialState->provideInitialState('formUrl', $this->urlGenerator->linkToRoute('forms.page.views', ['hash' => $form->getHash(), 'view' => 'submit']));
					return $this->provideEmptyContent(Constants::EMPTY_TRASHED, $form);
				}
			} catch (DoesNotExistException) {
			}
		}
		return $this->provideEmptyContent(Constants::EMPTY_NOTFOUND);
	}

	/**
	 * Provide empty content message response for a form
	 */
	protected function provideEmptyContent(string $renderAs, ?Form $form = null): TemplateResponse {
		Util::addScript($this->appName, 'forms-emptyContent');
		$this->initialState->provideInitialState('renderAs', $renderAs);

		$response = $this->provideTemplate(self::TEMPLATE_MAIN, $form);

		//Throttle on share token not found
		if ($renderAs === Constants::EMPTY_NOTFOUND) {
			$response->throttle();
		}

		return $response;
	}

	/**
	 * @return ?string the name of the team that owns a form, or else of its owner, null if the owner keeps their name private or does not exist
	 */
	private function getPublicOwnerName(Form $form): ?string {
		if ($form->getTeamId() !== null) {
			return $this->circlesService->getTeamName($form->getTeamId());
		}
		$owner = $this->userManager->get($form->getOwnerId());
		if (!$owner instanceof IUser) {
			return null;
		}
		$name = $this->accountManager->getAccount($owner)->getProperty(IAccountManager::PROPERTY_DISPLAYNAME);
		return $name->getScope() === IAccountManager::SCOPE_PRIVATE ? null : $name->getValue();
	}

	/**
	 * Helper function to create a template response from a form
	 * @param string $template
	 * @param Form $form Necessary to set header on public forms, not necessary for 'notfound'-template
	 * @return TemplateResponse
	 */
	protected function provideTemplate(string $template, ?Form $form = null, array $options = []): TemplateResponse {
		Util::addStyle($this->appName, 'forms-style');
		// If not logged in, use PublicTemplate
		if (!$this->userSession->isLoggedIn()) {
			Util::addStyle($this->appName, 'public');
			$response = new PublicTemplateResponse($this->appName, $template, array_merge([
				'id-app-content' => '#app-content-vue',
				'id-app-navigation' => null,
			], $options));

			// Set Header
			$response->setHeaderTitle($this->l10n->t('Forms'));
			if ($form !== null) {
				$response->setHeaderTitle($this->l10n->t('Forms') . ' · ' . $form->getTitle());

				$ownerName = $this->getPublicOwnerName($form);
				if ($ownerName !== null) {
					$response->setHeaderDetails($this->l10n->t('Shared by %s', [$ownerName]));
				}
			}
			return $response;
		}

		return new TemplateResponse($this->appName, $template, array_merge([
			'id-app-content' => '#app-content-vue',
			'id-app-navigation' => '#app-navigation-vue',
		], $options));
	}

	/**
	 * Insert the extended viewport Header on iPhones to prevent automatic zooming.
	 */
	protected function insertHeaderOnIos(): void {
		$USER_AGENT_IPHONE_SAFARI = '/^Mozilla\/5\.0 \(iPhone[^)]+\) AppleWebKit\/[0-9.]+ \(KHTML, like Gecko\) Version\/[0-9.]+ Mobile\/[0-9.A-Z]+ Safari\/[0-9.A-Z]+$/';
		if (preg_match($USER_AGENT_IPHONE_SAFARI, $this->request->getHeader('User-Agent'))) {
			Util::addHeader('meta', [
				'name' => 'viewport',
				'content' => 'width=device-width, initial-scale=1, minimum-scale=1, maximum-scale=1'
			]);
		}
	}

	/**
	 * Create the CSP for pages showing a form, allowing the video players of question media as frames
	 */
	protected function createPolicy(): ContentSecurityPolicy {
		$policy = new ContentSecurityPolicy();
		foreach (Constants::VIDEO_PLAYER_ORIGINS as $origin) {
			$policy->addAllowedFrameDomain($origin);
		}

		return $policy;
	}

	/**
	 * Set CSP options to allow the page be embedded using <iframe>
	 *
	 * @return TemplateResponse
	 */
	protected function setEmbeddedCSP(TemplateResponse $response): TemplateResponse {
		$policy = $this->createPolicy();
		$policy->addAllowedFrameAncestorDomain('*');

		$response->addHeader('X-Frame-Options', 'ALLOW');
		$response->setContentSecurityPolicy($policy);

		return $response;
	}
}

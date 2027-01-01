<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Dashboard;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\ResponseDefinitions;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\MediaService;
use OCA\Forms\Service\SubmissionService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\Dashboard\IConditionalWidget;
use OCP\Dashboard\IOptionWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetOptions;
use OCP\Defaults;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * Lists the newest responses to the form the user chose for the dashboard. Only available while there is such a form
 * and the user may see all responses to it.
 *
 * @psalm-import-type FormsRecentSubmission from ResponseDefinitions
 */
class FormResponsesWidget extends FormsWidget implements IConditionalWidget, IOptionWidget {
	private bool $formLoaded = false;
	private ?Form $form = null;

	/**
	 * @psalm-suppress PossiblyUnusedMethod
	 */
	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly FormsService $formsService,
		private readonly SubmissionService $submissionService,
		private readonly IUserConfig $userConfig,
		private readonly IUserSession $userSession,
		MediaService $mediaService,
		IURLGenerator $urlGenerator,
		IDateTimeFormatter $dateTimeFormatter,
		Defaults $defaults,
		IL10N $l10n,
	) {
		parent::__construct($mediaService, $urlGenerator, $dateTimeFormatter, $defaults, $l10n);
	}

	#[\Override]
	public function isEnabled(): bool {
		return $this->getForm() !== null;
	}

	#[\Override]
	public function getId(): string {
		return 'forms-form-responses';
	}

	#[\Override]
	public function getTitle(): string {
		return $this->l10n->t('%s: responses', [$this->getFormTitle($this->getForm()?->getTitle() ?? '')]);
	}

	#[\Override]
	public function getOrder(): int {
		return 79;
	}

	#[\Override]
	public function getUrl(): string {
		$form = $this->getForm();
		if ($form === null) {
			return parent::getUrl();
		}

		return $this->urlGenerator->linkToRouteAbsolute('forms.page.resultsViews', ['hash' => $form->getHash(), 'view' => 'responses']);
	}

	#[\Override]
	public function getWidgetOptions(): WidgetOptions {
		return new WidgetOptions(roundItemIcons: true);
	}

	#[\Override]
	protected function createItems(int $limit): array {
		$form = $this->getForm();
		return array_map(fn (array $submission): WidgetItem => new WidgetItem(
			$submission['userDisplayName'],
			$this->dateTimeFormatter->formatTimeSpan($submission['timestamp']),
			$this->getUrl(),
			$this->getAvatarUrl($submission),
			$submission['timestamp'] . '.' . $submission['id'],
		), $form === null ? [] : $this->submissionService->getRecentSubmissions($limit, $form));
	}

	#[\Override]
	protected function getMoreButtonText(): string {
		return $this->l10n->t('More responses');
	}

	#[\Override]
	protected function getEmptyContentMessage(): string {
		return $this->l10n->t('No recent responses');
	}

	/**
	 * @param FormsRecentSubmission $submission
	 * @return string the avatar of the respondent, a guest avatar with the initial of an unknown respondent, or one with
	 *                a question mark for an anonymous response
	 */
	private function getAvatarUrl(array $submission): string {
		return $submission['isAnonymous']
			? $this->urlGenerator->linkToRouteAbsolute('core.GuestAvatar.getAvatar', ['guestName' => '?', 'size' => 64])
			: $this->urlGenerator->linkToRouteAbsolute('core.avatar.getAvatar', ['userId' => str_replace('/', ' ', $submission['userId']), 'size' => 64, 'guestFallback' => true]);
	}

	/**
	 * @return ?Form the chosen form, null if there is none or the user may not see all responses to it
	 */
	private function getForm(): ?Form {
		if (!$this->formLoaded) {
			$this->form = $this->findForm();
			$this->formLoaded = true;
		}
		return $this->form;
	}

	private function findForm(): ?Form {
		$userId = $this->userSession->getUser()?->getUID();
		if ($userId === null) {
			return null;
		}
		$formId = (int)$this->userConfig->getValueString($userId, Application::APP_ID, Constants::USER_CONFIG_DASHBOARD_FORM, '0');
		if ($formId === 0) {
			return null;
		}

		try {
			$form = $this->formMapper->findById($formId);
		} catch (DoesNotExistException) {
			return null;
		}

		return $this->formsService->canSeeAllResults($form) ? $form : null;
	}
}

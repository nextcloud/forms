<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Reference;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\HeaderImageService;
use OCP\AppFramework\Db\IMapperException;
use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;

/**
 * Previews of links to forms of this instance, with the data and the actions the current user has access to
 *
 * @psalm-type FormsReferenceLink = array{hash: string, view: string}
 */
class FormReferenceProvider implements IReferenceProvider {
	public const RICH_OBJECT_TYPE = 'forms_form';

	/** @var array<string, ?array<string, mixed>> */
	private array $cards = [];

	/**
	 * @psalm-suppress PossiblyUnusedMethod
	 */
	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly ShareMapper $shareMapper,
		private readonly SubmissionMapper $submissionMapper,
		private readonly FormsService $formsService,
		private readonly HeaderImageService $headerImageService,
		private readonly IURLGenerator $urlGenerator,
		private readonly IUserManager $userManager,
		private readonly IL10N $l10n,
		private readonly ?string $userId,
	) {
	}

	#[\Override]
	public function matchReference(string $referenceText): bool {
		return $this->parseLink($referenceText) !== null;
	}

	/**
	 * @return ?IReference null if the form does not exist, is in the trash or is not accessible to the current user
	 */
	#[\Override]
	public function resolveReference(string $referenceText): ?IReference {
		$card = $this->getCard($referenceText);
		if ($card === null) {
			return null;
		}

		$reference = new Reference($referenceText);
		$reference->setTitle($card['title'] === '' ? $this->l10n->t('New form') : $card['title']);
		$reference->setDescription($card['description']);
		$reference->setImageUrl($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'forms-dark.svg')));
		$reference->setRichObject(self::RICH_OBJECT_TYPE, $card);
		return $reference;
	}

	#[\Override]
	public function getCachePrefix(string $referenceId): string {
		return $this->parseLink($referenceId)['hash'] ?? $referenceId;
	}

	/**
	 * The key changes with the language and the data of the preview, so a stored preview is never older than the form, its
	 * shares or the memberships of the user
	 */
	#[\Override]
	public function getCacheKey(string $referenceId): ?string {
		return $this->l10n->getLanguageCode() . '#' . md5(json_encode($this->getCard($referenceId), JSON_THROW_ON_ERROR));
	}

	/**
	 * @return ?FormsReferenceLink the hash of the form and the linked view, or null for any other address
	 */
	private function parseLink(string $link): ?array {
		$bases = array_map(
			fn (string $path): string => preg_quote($this->urlGenerator->getAbsoluteURL($path . '/apps/' . Application::APP_ID), '~'),
			['', '/index.php'],
		);
		$pattern = '~^(?:' . implode('|', $bases) . ')/([a-zA-Z0-9]{16,})(?:/(edit|submit(?:/\d+)?|results(?:/(?:summary|responses))?))?/?(?:[?#]\S*)?$~D';
		if (preg_match($pattern, $link, $matches) !== 1) {
			return null;
		}
		return ['hash' => $matches[1], 'view' => $matches[2] ?? ''];
	}

	/**
	 * @return ?array<string, mixed> the data of the preview, or null if there is none for the current user
	 */
	private function getCard(string $referenceText): ?array {
		if (!array_key_exists($referenceText, $this->cards)) {
			$link = $this->parseLink($referenceText);
			$this->cards[$referenceText] = $link === null ? null : $this->createCard($referenceText, $link);
		}
		return $this->cards[$referenceText];
	}

	/**
	 * @param FormsReferenceLink $link
	 * @return ?array<string, mixed>
	 */
	private function createCard(string $referenceText, array $link): ?array {
		if ($this->userId === null) {
			return null;
		}
		try {
			$form = $this->formMapper->findByHash($link['hash']);
		} catch (IMapperException) {
			return null;
		}
		$shares = $this->shareMapper->findByForm($form->getId());
		if ($this->formsService->checkUserAccess($form, $this->userId, $shares) !== true) {
			return null;
		}

		$permissions = $this->formsService->getPermissions($form, $shares);
		$isArchived = $this->formsService->isFormArchived($form);
		$canEdit = in_array(Constants::PERMISSION_EDIT, $permissions, true);
		$canSeeResults = in_array(Constants::PERMISSION_RESULTS, $permissions, true);
		$isManager = $canEdit || $canSeeResults;
		$hasResponded = $this->submissionMapper->hasFormSubmissionsByUser($form, $this->userId);
		$submissionCount = $canSeeResults || $form->getMaxSubmissions() !== null
			? $this->submissionMapper->countSubmissions($form->getId())
			: 0;
		$isLimitReached = $this->formsService->hasReachedMaxSubmissions($form, $submissionCount);

		$view = explode('/', $link['view'])[0];
		$opensForm = in_array($link['view'], ['', 'submit'], true);
		$canRespond = !$isLimitReached && $this->formsService->canSubmit($form, $shares, $hasResponded);

		return [
			...$this->getFormData(
				$form,
				$referenceText,
				showsContent: $this->formsService->canSeeQuestions($form, $permissions),
				showsExpiration: $isManager || $form->getShowExpiration(),
			),
			'isArchived' => $isArchived,
			'owner' => [
				'id' => $form->getOwnerId(),
				'displayName' => $this->userManager->getDisplayName($form->getOwnerId()) ?? $form->getOwnerId(),
			],
			'isLimitReached' => $isLimitReached,
			'hasResponded' => $hasResponded,
			'responseCount' => $canSeeResults ? $submissionCount : null,
			'view' => $view,
			'links' => [
				'submit' => $canRespond ? ($opensForm ? $referenceText : $this->getViewUrl($form, 'submit')) : null,
				'response' => $hasResponded && !$canSeeResults ? $this->urlGenerator->linkToRouteAbsolute('forms.page.resultsViews', ['hash' => $form->getHash(), 'view' => 'responses']) : null,
				'edit' => $canEdit && !$isArchived ? $this->getViewUrl($form, 'edit') : null,
				'results' => $canSeeResults ? ($view === 'results' ? $referenceText : $this->getViewUrl($form, 'results')) : null,
			],
		];
	}

	/**
	 * The data of a form that does not depend on the actions of the viewer
	 *
	 * @param bool $showsContent whether the viewer sees the description and the header image
	 * @param bool $showsExpiration whether the viewer sees the closing date
	 * @return array{title: string, link: string, color: ?string, opens: int, expires: int, isClosed: bool, description: string, headerImage: ?array<string, mixed>, headerImageVersion: ?string}
	 */
	private function getFormData(Form $form, string $referenceText, bool $showsContent, bool $showsExpiration): array {
		$headerImage = $showsContent ? $form->getHeaderImage() : null;

		return [
			'title' => $form->getTitle() ?? '',
			'link' => $referenceText,
			'color' => $form->getColor(),
			'opens' => $form->getOpens(),
			'expires' => $showsExpiration ? $form->getExpires() : 0,
			'isClosed' => $this->formsService->hasFormExpired($form),
			'description' => $showsContent ? ($form->getDescription() ?? '') : '',
			'headerImage' => $headerImage,
			'headerImageVersion' => isset($headerImage['library']) ? ($this->headerImageService->getVersions(true)[$headerImage['library']] ?? null) : null,
		];
	}

	private function getViewUrl(Form $form, string $view): string {
		return $this->urlGenerator->linkToRouteAbsolute('forms.page.views', ['hash' => $form->getHash(), 'view' => $view]);
	}
}

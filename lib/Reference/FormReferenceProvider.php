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
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\HeaderImageService;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Db\IMapperException;
use OCP\Collaboration\Reference\ADiscoverableReferenceProvider;
use OCP\Collaboration\Reference\IPublicReferenceProvider;
use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\Reference;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\IMemcache;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;

/**
 * Previews of links to forms of this instance. An internal link shows the data and the actions the current user has
 * access to, a public or embedded link shows everyone what its page shows. The Smart Picker offers the forms of the user
 * with the element that src/reference.ts registers for the id of this provider.
 *
 * @psalm-type FormsReferenceLink = array{type: 'internal'|'s'|'embed', hash: string, view: string}
 */
class FormReferenceProvider extends ADiscoverableReferenceProvider implements IPublicReferenceProvider {
	public const RICH_OBJECT_TYPE = 'forms_form';

	/** The number of different public links an address can fail to look up per period in seconds */
	public const MAX_FAILED_LOOKUPS = 100;
	private const FAILED_LOOKUPS_PERIOD = 1800;
	private const IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

	/** @var array<string, ?array<string, mixed>> */
	private array $cards = [];

	private readonly ICache $failedLookups;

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
		private readonly IAccountManager $accountManager,
		private readonly IRequest $request,
		ICacheFactory $cacheFactory,
		private readonly IL10N $l10n,
		private readonly ?string $userId,
	) {
		$this->failedLookups = $cacheFactory->createDistributed('forms_reference_failed_lookups');
	}

	#[\Override]
	public function getId(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getTitle(): string {
		return $this->l10n->t('Forms');
	}

	#[\Override]
	public function getOrder(): int {
		return 10;
	}

	#[\Override]
	public function getIconUrl(): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'forms-dark.svg'));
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
		return $this->createReference($referenceText, $this->getCard($referenceText));
	}

	/**
	 * @return ?IReference null for an internal link and for a public link that does not show its page
	 */
	#[\Override]
	public function resolveReferencePublic(string $referenceText, string $sharingToken): ?IReference {
		return $this->createReference($referenceText, $this->isPublicLink($referenceText) ? $this->getCard($referenceText) : null);
	}

	/**
	 * @param ?array<string, mixed> $card
	 */
	private function createReference(string $referenceText, ?array $card): ?IReference {
		if ($card === null) {
			return null;
		}

		$reference = new Reference($referenceText);
		$reference->setTitle($card['title'] === '' ? $this->l10n->t('New form') : $card['title']);
		$reference->setDescription($card['description']);
		$reference->setImageUrl($this->getIconUrl());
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

	#[\Override]
	public function getCacheKeyPublic(string $referenceId, string $sharingToken): ?string {
		return $this->isPublicLink($referenceId) ? $this->getCacheKey($referenceId) : '';
	}

	/**
	 * @return ?FormsReferenceLink the hash of the form or its public share and the linked view, or null for any other address
	 */
	private function parseLink(string $link): ?array {
		$bases = array_map(
			fn (string $path): string => preg_quote($this->urlGenerator->getAbsoluteURL($path . '/apps/' . Application::APP_ID), '~'),
			['', '/index.php'],
		);
		$base = '~^(?:' . implode('|', $bases) . ')';
		$end = '/?(?:[?#]\S*)?$~D';
		if (preg_match($base . '/([a-zA-Z0-9]{16,})(?:/(edit|submit(?:/\d+)?|results(?:/(?:summary|responses))?))?' . $end, $link, $matches) === 1) {
			return ['type' => 'internal', 'hash' => $matches[1], 'view' => $matches[2] ?? ''];
		}
		if (preg_match($base . '/(s|embed)/(' . Constants::PUBLIC_SHARE_HASH_REQUIREMENT . ')(?:/(summary))?' . $end, $link, $matches) === 1) {
			return ['type' => $matches[1] === 'embed' ? 'embed' : 's', 'hash' => $matches[2], 'view' => $matches[3] ?? ''];
		}
		return null;
	}

	private function isPublicLink(string $link): bool {
		return in_array($this->parseLink($link)['type'] ?? null, ['s', 'embed'], true);
	}

	/**
	 * @return ?array<string, mixed> the data of the preview, or null if there is none for the current user
	 */
	private function getCard(string $referenceText): ?array {
		if (!array_key_exists($referenceText, $this->cards)) {
			$link = $this->parseLink($referenceText);
			$this->cards[$referenceText] = match ($link['type'] ?? null) {
				null => null,
				'internal' => $this->createCard($referenceText, $link),
				default => $this->createPublicCard($referenceText, $link),
			};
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
	 * @param FormsReferenceLink $link
	 * @return ?array<string, mixed>
	 */
	private function createPublicCard(string $referenceText, array $link): ?array {
		$share = $this->findPublicShare($link);
		if ($share === null) {
			return null;
		}
		try {
			$form = $this->formMapper->findById($share->getFormId());
		} catch (IMapperException) {
			return null;
		}

		$isSummary = $link['view'] === 'summary';
		$isEmbedded = $link['type'] === 'embed';
		$showsSummary = in_array(Constants::PERMISSION_RESULTS_SUMMARY, $share->getPermissions(), true);
		$hasOpened = $this->formsService->hasFormOpened($form);
		$showsContent = $hasOpened && ($showsSummary || !$this->formsService->hasFormExpired($form));
		$isLimitReached = $showsContent
			&& $form->getMaxSubmissions() !== null
			&& $this->formsService->hasReachedMaxSubmissions($form, $this->submissionMapper->countSubmissions($form->getId()));
		$formRoute = $isEmbedded ? 'forms.page.embeddedFormView' : 'forms.page.publicLinkView';
		$summaryRoute = $isEmbedded ? 'forms.page.embeddedSummaryView' : 'forms.page.publicSummaryView';
		$ownerName = $this->getPublicOwnerName($form);

		return [
			...$this->getFormData(
				$form,
				$referenceText,
				showsContent: $showsContent,
				showsExpiration: $showsContent && $form->getShowExpiration(),
			),
			'isArchived' => false,
			'owner' => $ownerName === null ? null : ['id' => null, 'displayName' => $ownerName],
			'isLimitReached' => $isLimitReached,
			'hasResponded' => false,
			'responseCount' => null,
			'view' => $isSummary ? 'results' : '',
			'links' => [
				'submit' => $isLimitReached ? null : ($isSummary ? $this->getPublicUrl($formRoute, $link['hash']) : $referenceText),
				'response' => null,
				'edit' => null,
				'results' => $showsSummary && $hasOpened ? ($isSummary ? $referenceText : $this->getPublicUrl($summaryRoute, $link['hash'])) : null,
			],
		];
	}

	/**
	 * With a memory cache, failed lookups are counted for the requesting address, and no lookup runs once it has reached
	 * the maximum
	 *
	 * @param FormsReferenceLink $link
	 * @return ?Share null if the share does not exist or does not allow the linked page
	 */
	private function findPublicShare(array $link): ?Share {
		$network = $this->getRemoteNetwork();
		if ((int)$this->failedLookups->get($network) >= self::MAX_FAILED_LOOKUPS) {
			return null;
		}
		$permissions = [
			...($link['view'] === 'summary' ? [Constants::PERMISSION_RESULTS_SUMMARY] : []),
			...($link['type'] === 'embed' ? [Constants::PERMISSION_EMBED] : []),
		];
		try {
			$share = $this->formsService->getPublicShare($link['hash']);
			if (array_diff($permissions, $share->getPermissions()) === []) {
				return $share;
			}
		} catch (IMapperException) {
		}
		if ($this->failedLookups instanceof IMemcache
			&& $this->failedLookups->add($network . '#' . $link['hash'], 1, self::FAILED_LOOKUPS_PERIOD)) {
			$this->failedLookups->add($network, 0, self::FAILED_LOOKUPS_PERIOD);
			$this->failedLookups->inc($network);
		}
		return null;
	}

	/**
	 * @return string the requesting IPv4 address or the /56 network of an IPv6 address, as hexadecimal digits
	 */
	private function getRemoteNetwork(): string {
		$address = explode('%', $this->request->getRemoteAddress())[0];
		$binary = $address === '' ? '' : (string)inet_pton($address);
		return bin2hex(str_starts_with($binary, self::IPV4_MAPPED_PREFIX) ? substr($binary, -4) : substr($binary, 0, 7));
	}

	/**
	 * @return ?string the display name of the owner, or null if they do not show it to the public
	 */
	private function getPublicOwnerName(Form $form): ?string {
		$owner = $this->userManager->get($form->getOwnerId());
		if ($owner === null) {
			return null;
		}
		$displayName = $this->accountManager->getAccount($owner)->getProperty(IAccountManager::PROPERTY_DISPLAYNAME);
		return $displayName->getScope() === IAccountManager::SCOPE_PRIVATE ? null : $displayName->getValue();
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

	private function getPublicUrl(string $route, string $hash): string {
		return $this->urlGenerator->linkToRouteAbsolute($route, ['hash' => $hash]);
	}

	private function getViewUrl(Form $form, string $view): string {
		return $this->urlGenerator->linkToRouteAbsolute('forms.page.views', ['hash' => $form->getHash(), 'view' => $view]);
	}
}

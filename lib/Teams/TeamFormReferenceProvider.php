<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Teams;

use OCA\Forms\Constants;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\IURLGenerator;

/**
 * Resolves the addresses under which the page of a team embeds its forms. Other links to forms are left alone.
 */
class TeamFormReferenceProvider implements IReferenceProvider {
	public const RICH_OBJECT_TYPE = 'forms_team_form';

	private const FRAGMENT = '#team';

	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly FormsService $formsService,
		private readonly IURLGenerator $urlGenerator,
		private readonly ?string $userId,
	) {
	}

	/**
	 * @param string $editUrl the absolute address of the editor of a form
	 * @return string the address that resolves to the embedded form
	 */
	public static function getReferenceUrl(string $editUrl): string {
		return $editUrl . self::FRAGMENT;
	}

	#[\Override]
	public function matchReference(string $referenceText): bool {
		return $this->getHash($referenceText) !== null;
	}

	/**
	 * The reference holds the ID and the hash of the form, but none of its content
	 */
	#[\Override]
	public function resolveReference(string $referenceText): ?IReference {
		$hash = $this->getHash($referenceText);
		if ($hash === null) {
			return null;
		}
		try {
			$form = $this->formMapper->findByHash($hash);
		} catch (DoesNotExistException) {
			return null;
		}
		if ($form->getTeamId() === null
			|| array_intersect($this->formsService->getPermissions($form), [Constants::PERMISSION_EDIT, Constants::PERMISSION_RESULTS]) === []) {
			return null;
		}

		$reference = new Reference($referenceText);
		$reference->setRichObject(self::RICH_OBJECT_TYPE, ['id' => $form->getId(), 'hash' => $hash]);
		return $reference;
	}

	#[\Override]
	public function getCachePrefix(string $referenceId): string {
		return $this->getHash($referenceId) ?? $referenceId;
	}

	#[\Override]
	public function getCacheKey(string $referenceId): ?string {
		return $this->userId ?? '';
	}

	private function getHash(string $url): ?string {
		if (!str_ends_with($url, self::FRAGMENT) || preg_match('~/([a-zA-Z0-9]{16,})/edit#~', $url, $matches) !== 1) {
			return null;
		}
		$editUrl = $this->urlGenerator->linkToRouteAbsolute('forms.page.views', ['hash' => $matches[1], 'view' => 'edit']);
		return self::getReferenceUrl($editUrl) === $url ? $matches[1] : null;
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Constants;
use OCA\Forms\Db\Label;
use OCA\Forms\Db\LabelMapper;
use OCP\DB\Exception;

/**
 * The rules for the labels of a user
 */
class LabelService {
	public function __construct(
		private readonly LabelMapper $labelMapper,
	) {
	}

	/**
	 * Create a label, placed after the last label of the user, or after Favorites for the first one
	 *
	 * @throws \InvalidArgumentException The name is empty, too long or already used, or the user has the most labels allowed
	 */
	public function createLabel(string $userId, string $name): Label {
		$sections = $this->labelMapper->findOrCreateByUser($userId);
		$labels = array_filter($sections, fn (Label $label) => $label->isCustom());
		if (count($labels) >= Constants::MAX_LABELS_PER_USER) {
			throw new \InvalidArgumentException('Too many labels');
		}

		$label = new Label();
		$label->setUserId($userId);
		$label->setName($this->checkName($name, $labels));
		$anchors = $labels !== [] ? $labels : array_filter($sections, fn (Label $label) => $label->getType() === Constants::LABEL_TYPE_FAVORITES);
		$sortOrder = max(array_map(fn (Label $label) => $label->getSortOrder(), $anchors !== [] ? $anchors : $sections)) + 1;
		$label->setSortOrder($sortOrder);

		return $this->saveLabel($label, true);
	}

	/**
	 * Rename a label
	 *
	 * @throws \InvalidArgumentException The name is empty, too long or used by another label of the user
	 */
	public function renameLabel(Label $label, string $name): Label {
		$otherLabels = array_filter(
			$this->labelMapper->findByUser($label->getUserId()),
			fn (Label $other) => $other->isCustom() && $other->getId() !== $label->getId(),
		);
		$label->setName($this->checkName($name, $otherLabels));

		return $this->saveLabel($label, false);
	}

	/**
	 * The name without surrounding spaces
	 */
	public static function trimName(string $name): string {
		return preg_replace('/^[\s\p{Z}]++|(?<![\s\p{Z}])[\s\p{Z}]++$/u', '', $name) ?? '';
	}

	/**
	 * The label with a name, compared without regard to case
	 *
	 * @param array<Label> $labels
	 */
	public static function findByName(array $labels, string $name): ?Label {
		foreach ($labels as $label) {
			if (mb_strtolower($label->getName()) === mb_strtolower($name)) {
				return $label;
			}
		}
		return null;
	}

	/**
	 * @param array<Label> $otherLabels the user's labels the name must differ from
	 * @return string the trimmed name
	 * @throws \InvalidArgumentException
	 */
	private function checkName(string $name, array $otherLabels): string {
		$name = self::trimName($name);
		if ($name === '' || mb_strlen($name) > Constants::MAX_STRING_LENGTHS['labelName']) {
			throw new \InvalidArgumentException('Invalid label name');
		}
		if (self::findByName($otherLabels, $name) !== null) {
			throw new \InvalidArgumentException('Label name already used');
		}
		return $name;
	}

	/**
	 * @throws \InvalidArgumentException a label of the user got the same name meanwhile
	 */
	private function saveLabel(Label $label, bool $new): Label {
		try {
			return $new ? $this->labelMapper->insertAt($label) : $this->labelMapper->update($label);
		} catch (Exception $e) {
			if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new \InvalidArgumentException('Label name already used', previous: $e);
			}
			throw $e;
		}
	}
}

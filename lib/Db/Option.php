<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCA\Forms\ResponseDefinitions;
use OCP\AppFramework\Db\Entity;

/**
 * @psalm-import-type FormsMedia from ResponseDefinitions
 * @psalm-import-type FormsOption from ResponseDefinitions
 * @method int|float getQuestionId()
 * @method void setQuestionId(int|float $value)
 * @method string getText()
 * @method void setText(string $value)
 * @method int getOrder();
 * @method void setOrder(int $value)
 * @method string getOptionType()
 * @method void setOptionType(string $value)
 * @method ?string getName()
 * @method ?string getMediaJson()
 * @method void setMediaJson(?string $value)
 */
class Option extends Entity {
	use CorrelationIdTrait;

	// For 32bit PHP long integers, like IDs, are represented by floats
	protected int|float|null $questionId;
	protected ?string $text;
	protected ?int $order;
	protected ?string $optionType;
	protected ?string $mediaJson;
	protected ?string $name;

	/**
	 * Set the technical name, empty for none
	 */
	public function setName(?string $name): void {
		$this->setter('name', [$name === '' ? null : $name]);
		$this->markFieldUpdated('name');
	}

	/**
	 * Option constructor.
	 */
	public function __construct() {
		$this->questionId = null;
		$this->text = null;
		$this->order = null;
		$this->optionType = null;
		$this->mediaJson = null;
		$this->name = null;
		$this->addType('questionId', 'integer');
		$this->addType('order', 'integer');
		$this->addType('text', 'string');
		$this->addType('optionType', 'string');
		$this->addType('mediaJson', 'string');
		$this->addType('name', 'string');
	}

	/**
	 * The image shown with the option, or null for none or if it is not a valid JSON object
	 *
	 * @return ?FormsMedia
	 */
	public function getMedia(): ?array {
		try {
			$media = json_decode($this->getMediaJson() ?? 'null', true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		return is_array($media) && $media !== [] && !array_is_list($media) ? $media : null;
	}

	/**
	 * @param ?FormsMedia $media
	 */
	public function setMedia(?array $media): void {
		$this->setMediaJson($media === null ? null : json_encode($media, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
		$this->markFieldUpdated('mediaJson');
	}

	public function read(): array {
		return [
			'id' => $this->getId(),
			'correlationId' => (string)$this->getCorrelationId(),
			'questionId' => $this->getQuestionId(),
			'order' => $this->getOrder(),
			'text' => (string)$this->getText(),
			'name' => (string)$this->getName(),
			'optionType' => $this->getOptionType(),
			'media' => $this->getMedia(),
		];
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Exception\InvalidFormFileException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Template\ITemplateManager;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Templates for new forms: the form files in the Templates folder of the current user and its subfolders
 *
 * @psalm-import-type FormsTemplate from \OCA\Forms\ResponseDefinitions
 */
class TemplateService {
	public function __construct(
		private readonly FormFileService $formFileService,
		private readonly ITemplateManager $templateManager,
		private readonly IRootFolder $rootFolder,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * The templates of the current user, sorted by title and name. Files that are no valid form file are left out.
	 *
	 * @param ?int $limit return only this many templates, the most recently changed ones first
	 * @return list<FormsTemplate>
	 */
	public function getTemplates(string $userId, ?int $limit = null): array {
		if (!$this->templateManager->hasTemplateDirectory()) {
			return [];
		}
		$files = array_filter($this->getTemplateFolder($userId)->search(FormFileService::FILE_EXTENSION), self::isTemplate(...));
		usort($files, static fn (File $left, File $right): int
			=> ($limit === null ? 0 : $right->getMTime() <=> $left->getMTime()) ?: strnatcasecmp($left->getName(), $right->getName()));

		$templates = [];
		foreach (array_slice($files, 0, Constants::MAX_TEMPLATE_FILES) as $file) {
			if (count($templates) === ($limit ?? Constants::MAX_TEMPLATES)) {
				break;
			}
			try {
				$templates[] = [
					'id' => $file->getId(),
					'name' => substr($file->getName(), 0, -strlen(FormFileService::FILE_EXTENSION)),
				] + $this->formFileService->getSummary($this->read($file));
			} catch (InvalidFormFileException|NotFoundException $e) {
				$this->logger->info('Ignoring the invalid form template {file}', ['file' => $file->getPath(), 'exception' => $e]);
			}
		}
		if ($limit === null) {
			usort($templates, static fn (array $left, array $right): int => strnatcasecmp($left['title'], $right['title']) ?: strnatcasecmp($left['name'], $right['name']));
		}
		return $templates;
	}

	/**
	 * The content of a template of the current user
	 *
	 * @param int $templateId the id of the file
	 * @throws InvalidFormFileException the file is too large
	 * @throws NotFoundException there is no such template, or it cannot be read
	 */
	public function getContent(string $userId, int $templateId): string {
		$file = $this->templateManager->hasTemplateDirectory()
			? $this->getTemplateFolder($userId)->getFirstNodeById($templateId)
			: null;
		if ($file === null || !self::isTemplate($file)) {
			throw new NotFoundException();
		}
		return $this->read($file);
	}

	/**
	 * Save a form as a template of the current user, creating the Templates folder if there is none. A number is
	 * appended to the file name if it is taken.
	 *
	 * @param bool $confirmationMail whether to include the confirmation mail
	 * @param bool $datesAndAccess whether to include the opening and expiration date and the access of all users
	 * @param bool $labels whether to include the names of the labels
	 * @return string the path of the file in the files of the user
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function saveTemplate(Form $form, string $userId, bool $confirmationMail = false, bool $datesAndAccess = false, bool $labels = false): string {
		$content = $this->formFileService->export($form, $userId, $confirmationMail, $datesAndAccess, $labels);

		if (!$this->templateManager->hasTemplateDirectory()
			&& $this->templateManager->initializeTemplateDirectory($this->l10n->t('Templates'), $userId, false) === '') {
			throw new NotPermittedException('Could not create the Templates folder');
		}
		$folder = $this->getTemplateFolder($userId);
		$name = $this->formFileService->getFileName($form);
		for ($number = 2; $folder->nodeExists($name); $number++) {
			$name = $this->formFileService->getFileName($form, ' (' . $number . ')');
		}
		$file = $folder->newFile($name, $content);

		return ltrim((string)$this->rootFolder->getUserFolder($userId)->getRelativePath($file->getPath()), '/');
	}

	/**
	 * @throws NotFoundException
	 */
	private function getTemplateFolder(string $userId): Folder {
		$folder = $this->rootFolder->getUserFolder($userId)->get($this->templateManager->getTemplatePath());
		if (!$folder instanceof Folder) {
			throw new NotFoundException();
		}
		return $folder;
	}

	/**
	 * @throws InvalidFormFileException
	 * @throws NotFoundException
	 */
	private function read(File $file): string {
		$this->formFileService->checkSize($file->getSize());
		try {
			return $file->getContent();
		} catch (\Exception $e) {
			throw new NotFoundException($e->getMessage(), 0, $e);
		}
	}

	/**
	 * @psalm-assert-if-true File $node
	 */
	private static function isTemplate(Node $node): bool {
		return $node instanceof File && str_ends_with(strtolower($node->getName()), FormFileService::FILE_EXTENSION);
	}
}

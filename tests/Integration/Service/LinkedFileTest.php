<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\Service;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\Files\IRootFolder;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @group DB
 */
class LinkedFileTest extends IntegrationBase {
	private const OWNER = 'linked_file_owner';
	private const COLLABORATOR = 'linked_file_collaborator';
	private const GROUP = 'linked_file_group';

	protected array $users = [
		self::OWNER => 'Form owner',
		self::COLLABORATOR => 'Collaborator',
	];

	private FormMapper $formMapper;
	private IGroup $group;

	public function setUp(): void {
		parent::setUp();

		$this->formMapper = \OCP\Server::get(FormMapper::class);
		$this->group = \OCP\Server::get(IGroupManager::class)->createGroup(self::GROUP);
		$this->group->addUser(\OCP\Server::get(IUserManager::class)->get(self::COLLABORATOR));
	}

	public function tearDown(): void {
		\OCP\Server::get(IUserSession::class)->setUser(null);
		foreach ($this->formMapper->findAllByOwnerId(self::OWNER, null, true) as $form) {
			$this->formMapper->deleteForm($form);
		}
		\OCP\Server::get(IGroupManager::class)->get(self::GROUP)?->delete();

		parent::tearDown();
	}

	public static function dataGroupDeleted(): array {
		return [
			'file of the collaborator' => [self::COLLABORATOR, 'files', true],
			'file in the trash bin of the collaborator' => [self::COLLABORATOR, 'files_trashbin/files', true],
			'file of the form owner' => [self::OWNER, 'files', false],
		];
	}

	#[DataProvider('dataGroupDeleted')]
	public function testGroupDeleted(string $fileOwnerId, string $path, bool $isUnlinked): void {
		$userManager = \OCP\Server::get(IUserManager::class);
		$userSession = \OCP\Server::get(IUserSession::class);
		$userSession->setUser($userManager->get($fileOwnerId));
		$folder = \OCP\Server::get(IRootFolder::class)->getUserFolder($fileOwnerId)->getParent();
		foreach (explode('/', $path) as $name) {
			$folder = $folder->nodeExists($name) ? $folder->get($name) : $folder->newFolder($name);
		}
		$file = $folder->newFile('results.csv', '');
		$userSession->setUser($userManager->get(self::OWNER));
		\OC_Util::tearDownFS();

		$form = new Form();
		$form->setHash('linkedFileHash');
		$form->setTitle('Linked file');
		$form->setDescription('');
		$form->setOwnerId(self::OWNER);
		$form->setCreated(time());
		$form->setLastUpdated(time());
		$form->setFileId($file->getId());
		$form->setFileFormat('csv');
		$form = $this->formMapper->insert($form);
		$share = new Share();
		$share->setFormId($form->getId());
		$share->setShareType(IShare::TYPE_GROUP);
		$share->setShareWith(self::GROUP);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);
		\OCP\Server::get(ShareMapper::class)->insert($share);

		$this->group->delete();

		$this->assertSame($isUnlinked ? null : $file->getId(), $this->formMapper->findById($form->getId())->getFileId());
	}
}

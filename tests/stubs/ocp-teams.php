<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Reference for the parts of OCP that team-owned forms use and Nextcloud 33 does not have.
// Keep in sync with the classes shipped by the Nextcloud server (OCP).

namespace OCP\Common\Exception {
	class NotPermittedException extends \Exception {
	}
}

namespace OCP\Teams {
	class TeamFolder {
		public function __construct(
			private int $id,
			private string $mountPoint,
			private ?int $quota = null,
		) {
		}
		public function getId(): int {
			return $this->id;
		}
		public function getMountPoint(): string {
			return $this->mountPoint;
		}
		public function getQuota(): ?int {
			return $this->quota;
		}
	}

	interface ITeamFolderProvider extends ITeamResourceProvider {
		public function getTeamFolder(string $teamId): ?TeamFolder;

		public function unlinkTeamFolder(string $teamId): ?TeamFolder;
	}

	class TeamResource {
		public function __construct(
			ITeamResourceProvider $teamResourceProvider,
			string $resourceId,
			string $label,
			string $url,
			?string $iconSvg = null,
			?string $iconURL = null,
			?string $iconEmoji = null,
			?string $referenceUrl = null,
			bool $canRename = false,
			bool $canDelete = false,
		) {
		}
	}

	interface ITeamOwnedResourceProvider extends ITeamResourceProvider {
		/**
		 * @param list<string> $resourceIds
		 * @return list<TeamResource>
		 */
		public function getOwnedByTeam(string $teamId, array $resourceIds): array;

		/**
		 * @return list<array{id: string, label: string}>
		 */
		public function getCreateActions(string $teamId, string $userId, ?TeamFolder $folder): array;
		public function createResourceForAction(string $actionId, string $teamId, string $teamName, string $userId, ?TeamFolder $folder): TeamResource;
		public function renameResource(string $teamId, string $resourceId, string $userId, string $name): TeamResource;
		public function deleteResource(string $teamId, string $resourceId, string $userId): void;
		public function getOwningTeamId(string $objectType, string $objectId): ?string;
	}

	interface ITeamManager {
		public function getTeamFolderProvider(): ?ITeamFolderProvider;
	}
}

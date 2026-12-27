<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Reference for the parts of OCP\Teams that Nextcloud 33 does not have.
// Keep in sync with the classes shipped by the Nextcloud server (OCP).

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

	interface ITeamManager {
		public function getTeamFolderProvider(): ?ITeamFolderProvider;
	}
}

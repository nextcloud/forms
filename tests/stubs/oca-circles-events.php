<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Model {
	class Membership {
		public function getSingleId(): string {
		}

		public function getCircleId(): string {
		}
	}
}

namespace OCA\Circles\Events {
	use OCA\Circles\Model\Membership;
	use OCP\EventDispatcher\Event;

	class MembershipsRemovedEvent extends Event {
		/** @return Membership[] */
		public function getMemberships(): array {
		}
	}
}

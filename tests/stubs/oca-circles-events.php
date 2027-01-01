<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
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
	use OCA\Circles\Model\Circle;
	use OCA\Circles\Model\Member;
	use OCA\Circles\Model\Membership;
	use OCP\EventDispatcher\Event;

	class CircleGenericEvent extends Event {
		public function getCircle(): Circle {
		}
	}

	class ChangingCircleOwnerEvent extends CircleGenericEvent {
		public function getNewOwner(): Member {
		}
	}

	class DestroyingCircleEvent extends CircleGenericEvent {
	}

	class MembershipsRemovedEvent extends Event {
		/** @return Membership[] */
		public function getMemberships(): array {
		}
	}
}

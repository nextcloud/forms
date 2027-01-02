<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\AppInfo;

use OCA\Analytics\Datasource\DatasourceEvent;
use OCA\Circles\Events\MembershipsRemovedEvent;
use OCA\Forms\Capabilities;
use OCA\Forms\FormsMigrator;
use OCA\Forms\Listener\AnalyticsDatasourceListener;
use OCA\Forms\Listener\CommentsEntityListener;
use OCA\Forms\Listener\GroupDeletedListener;
use OCA\Forms\Listener\LinkedFileMembershipListener;
use OCA\Forms\Listener\UserDeletedListener;
use OCA\Forms\Listener\UserPreferenceListener;
use OCA\Forms\Listener\UserRemovedFromGroupListener;
use OCA\Forms\Middleware\ThrottleFormAccessMiddleware;
use OCA\Forms\Search\SearchProvider;
use OCA\Forms\ShareReview\ShareReviewListener;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Comments\CommentsEntityEvent;
use OCP\Config\BeforePreferenceSetEvent;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\Share\ShareReview\RegisterShareReviewSourceEvent;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'forms';

	/**
	 * Application constructor.
	 * @param array $urlParams
	 */
	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	/**
	 * Registration Logic
	 * @param IRegistrationContext $context
	 */
	#[\Override]
	public function register(IRegistrationContext $context): void {
		// Register composer autoloader
		include_once __DIR__ . '/../../vendor/autoload.php';

		$context->registerCapability(Capabilities::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, GroupDeletedListener::class);
		$context->registerEventListener(UserRemovedEvent::class, UserRemovedFromGroupListener::class);
		$context->registerEventListener(BeforeGroupDeletedEvent::class, LinkedFileMembershipListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, LinkedFileMembershipListener::class, 10);
		$context->registerEventListener(UserRemovedEvent::class, LinkedFileMembershipListener::class);
		$context->registerEventListener(MembershipsRemovedEvent::class, LinkedFileMembershipListener::class);
		$context->registerEventListener(DatasourceEvent::class, AnalyticsDatasourceListener::class);
		$context->registerEventListener(CommentsEntityEvent::class, CommentsEntityListener::class);
		$context->registerEventListener(RegisterShareReviewSourceEvent::class, ShareReviewListener::class);
		$context->registerEventListener(BeforePreferenceSetEvent::class, UserPreferenceListener::class);
		$context->registerMiddleware(ThrottleFormAccessMiddleware::class);
		$context->registerSearchProvider(SearchProvider::class);
		$context->registerUserMigrator(FormsMigrator::class);
	}

	/**
	 * Boot Logic
	 * @param IBootContext $context
	 */
	#[\Override]
	public function boot(IBootContext $context): void {
		// No boot logic here yet...
	}
}

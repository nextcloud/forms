<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\Constants;
use OCA\Forms\ResponseDefinitions;
use OCA\Forms\Service\ConfigService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The admin settings of Forms
 *
 * @psalm-import-type FormsAppConfig from ResponseDefinitions
 */
#[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
class ConfigController extends ApiController {
	public function __construct(
		protected $appName,
		private readonly ConfigService $configService,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		IRequest $request,
		private readonly AuditLogger $auditLogger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the admin settings of Forms, and whether mail is configured and the current user may create forms
	 *
	 * @return DataResponse<Http::STATUS_OK, FormsAppConfig, array{}>
	 *
	 * 200: the settings
	 */
	#[FrontpageRoute(verb: 'GET', url: '/config')]
	public function getAppConfig(): DataResponse {
		return new DataResponse($this->configService->getAppConfig());
	}

	/**
	 * Change one admin setting of Forms; a boolean, a list of group IDs or a number, depending on the setting
	 *
	 * @param string $configKey the setting to change
	 * @param bool|int|list<string> $configValue its new value: a boolean, a number or a list of group IDs, depending on the setting
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, string, array{}>
	 *
	 * 200: the setting was changed
	 * 400: the setting is unknown, or the value has the wrong type or is out of range, or confirmation emails are enabled without a configured mail server
	 */
	#[FrontpageRoute(verb: 'PATCH', url: '/config')]
	public function updateAppConfig(string $configKey, mixed $configValue): DataResponse {
		$this->logger->debug('Updating AppConfig: {configKey} => {configValue}', [
			'configKey' => $configKey,
			'configValue' => $configValue
		]);

		// Check for allowed keys
		if (!in_array($configKey, Constants::CONFIG_KEYS, true)) {
			return new DataResponse('Unknown appConfig key: ' . $configKey, Http::STATUS_BAD_REQUEST);
		}

		if ($configKey === Constants::CONFIG_KEY_ALLOWCONFIRMATIONEMAIL && $configValue === true && !$this->configService->isMailConfigured()) {
			return new DataResponse('Mail server is not configured', Http::STATUS_BAD_REQUEST);
		}

		$hasType = match (Constants::CONFIG_KEY_TYPES[$configKey]) {
			'bool' => is_bool($configValue),
			'array' => is_array($configValue),
			'int' => is_int($configValue),
		};
		if (!$hasType) {
			return new DataResponse('Invalid value for ' . $configKey, Http::STATUS_BAD_REQUEST);
		}

		if ($configKey === Constants::CONFIG_KEY_TRASHRETENTIONDAYS
			&& ($configValue < Constants::TRASH_RETENTION_DAYS_MIN || $configValue > Constants::TRASH_RETENTION_DAYS_MAX)) {
			return new DataResponse('Invalid value for ' . $configKey, Http::STATUS_BAD_REQUEST);
		}

		// Set on DB with typed setters
		try {
			switch (Constants::CONFIG_KEY_TYPES[$configKey]) {
				case 'bool':
					$this->appConfig->setAppValueBool($configKey, $configValue);
					break;

				case 'array':
					$this->appConfig->setAppValueArray($configKey, $configValue);
					break;

				case 'int':
					$this->appConfig->setAppValueInt($configKey, $configValue);
					break;
			}
		} catch (\InvalidArgumentException) {
			return new DataResponse('Invalid value for ' . $configKey, Http::STATUS_BAD_REQUEST);
		}

		// All settings are booleans, integers or group IDs
		$this->auditLogger->log(Operation::ConfigUpdated, 'Forms setting %s was changed', [
			'configKey' => $configKey,
			'configValue' => $configValue,
		]);

		return new DataResponse();
	}
}

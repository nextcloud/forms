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
use OCA\Forms\Service\ConfigService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class ConfigController extends ApiController {
	public function __construct(
		protected $appName,
		private readonly ConfigService $configService,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		IRequest $request,
		private readonly AuditLogger $auditLogger,
		private readonly IL10N $l10n,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the current AppConfig
	 * @return DataResponse
	 */
	#[FrontpageRoute(verb: 'GET', url: '/config')]
	public function getAppConfig(): DataResponse {
		return new DataResponse($this->configService->getAppConfig());
	}

	/**
	 * Update values on appConfig.
	 * Admin required, thus not checking separately.
	 *
	 * @param string $configKey AppConfig Key to store
	 * @param mixed $configValue Corresponding AppConfig Value
	 *
	 */
	#[FrontpageRoute(verb: 'PATCH', url: '/config')]
	public function updateAppConfig(string $configKey, mixed $configValue): DataResponse {
		$this->logger->debug('Updating AppConfig: {configKey} => {configValue}', [
			'configKey' => $configKey,
			'configValue' => $configValue
		]);

		// Check for allowed keys
		if (!in_array($configKey, Constants::CONFIG_KEYS)) {
			return new DataResponse('Unknown appConfig key: ' . $configKey, Http::STATUS_BAD_REQUEST);
		}

		if ($configKey === Constants::CONFIG_KEY_ALLOWCONFIRMATIONEMAIL && $configValue === true && !$this->configService->isMailConfigured()) {
			return new DataResponse('Mail server is not configured', Http::STATUS_BAD_REQUEST);
		}

		if ($configKey === Constants::CONFIG_KEY_RESULTWEBHOOKTIMEOUT
			&& (!is_int($configValue) || $configValue < 1 || $configValue > Constants::RESULT_WEBHOOK_MAX_TIMEOUT)) {
			return new DataResponse($this->l10n->t('The timeout must be between 1 and %d seconds.', [Constants::RESULT_WEBHOOK_MAX_TIMEOUT]), Http::STATUS_BAD_REQUEST);
		}

		if ($configKey === Constants::CONFIG_KEY_RESULTWEBHOOKALLOWEDHOSTS) {
			if (!is_array($configValue)) {
				return new DataResponse($this->l10n->t('The allowed hosts must be a list of host names.'), Http::STATUS_BAD_REQUEST);
			}
			$hosts = [];
			$httpHosts = [];
			foreach ($configValue as $entry) {
				$entry = is_string($entry) ? strtolower(trim($entry)) : '';
				if ($entry === '') {
					continue;
				}
				$host = rtrim((string)preg_replace('#^https?://#', '', $entry), '/');
				if (!self::isValidHost($host)) {
					return new DataResponse($this->l10n->t('"%s" is not a valid host name. Enter only the host, e.g. n8n.example.com, or http://host to also allow unencrypted http.', [$entry]), Http::STATUS_BAD_REQUEST);
				}
				$hosts[] = $host;
				if (str_starts_with($entry, 'http://')) {
					$httpHosts[] = $host;
				}
			}
			// "http://host" allows http in addition to https, so it replaces a plain "host" entry
			$configValue = array_map(
				static fn (string $host): string => in_array($host, $httpHosts, true) ? 'http://' . $host : $host,
				array_values(array_unique($hosts)),
			);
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

		// All settings are booleans, integers, group IDs or hostnames
		$this->auditLogger->log(Operation::ConfigUpdated, 'Forms setting %s was changed', [
			'configKey' => $configKey,
			'configValue' => $configValue,
		]);

		return new DataResponse();
	}

	private static function isValidHost(string $host): bool {
		if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
			return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		}
		return filter_var($host, FILTER_VALIDATE_IP) !== false
			|| filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
	}
}

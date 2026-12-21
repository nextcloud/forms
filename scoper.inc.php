<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use Symfony\Component\Finder\Finder;

$productionDependencies = array_map(
	static fn (string $package): string => 'vendor/' . trim($package),
	file('.scoper-production-dependencies', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
);

return [
	'prefix' => 'OCA\\Forms\\Vendor',
	'output-dir' => 'lib/Vendor/',
	'finders' => [
		Finder::create()
			->files()
			->ignoreVCS(true)
			->notName('autoload.php')
			->exclude('Command')
			->in($productionDependencies),
	],
];

#!/usr/bin/env php
<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

$sourceDirectory = $argv[1];
$sourceDirectory = rtrim($sourceDirectory, '/') . '/';

if (!str_starts_with($sourceDirectory, '/')) {
	$sourceDirectory = getcwd() . '/' . $sourceDirectory;
}

$stripNamespacePrefix = str_replace('\\\\', '\\', $argv[2] ?? '');
if ($stripNamespacePrefix) {
	printf("Namespace Prefix to strip from destination dir is %s%s", $stripNamespacePrefix, PHP_EOL);
}

if (!file_exists($sourceDirectory) || !is_dir($sourceDirectory)) {
	print("Directory not found");
	exit(1);
}

$inputDirectory = $sourceDirectory;
if (is_dir($sourceDirectory . 'vendor')) {
	$inputDirectory = $sourceDirectory . 'vendor/';
}

$organizationList = [];
foreach(scandir($inputDirectory) as $file) {
	if (!is_dir($inputDirectory . $file) || $file === '.' || $file === '..') {
		continue;
	}
	$organizationList[] = $inputDirectory . $file . '/';
}

$projectList = [];
foreach($organizationList as $organizationDir) {
	if (file_exists($organizationDir . 'composer.json')) {
		$projectList[] = $organizationDir;
		continue;
	}
	foreach(scandir($organizationDir) as $file) {
		if (!is_dir($organizationDir . $file) || $file === '.' || $file === '..') {
			continue;
		}
		$projectList[] = $organizationDir . $file . '/';
	}
}

foreach ($projectList as $projectDir) {
	if (!file_exists($projectDir . 'composer.json')) {
		continue;
	}
	$projectInfo = json_decode(file_get_contents($projectDir . 'composer.json'), true);
	if (!isset($projectInfo['autoload']['psr-4'])) {
		printf("No supported autoload configuration in %s" . PHP_EOL, $projectDir);
		exit(2);
	}
	foreach ($projectInfo['autoload']['psr-4'] as $namespace => $codeDir) {
		if ($stripNamespacePrefix !== '' && strpos($namespace, $stripNamespacePrefix) === 0) {
			$namespace = str_replace($stripNamespacePrefix, '', $namespace);
		}
		$destination = $sourceDirectory . '/build/' . str_replace('\\', '/', $namespace);
		if (file_exists($destination)) {
			rmdir_recursive($destination);
		}
		mkdir(dirname($destination), 0777, true);
		if (!rename($projectDir . $codeDir, $destination)) {
			printf("Failed to move %s to %s" . PHP_EOL, $projectDir . $codeDir, $destination);
			exit(3);
		}
	}
}

foreach($organizationList as $organizationDir) {
	if (is_dir($organizationDir)) {
		rmdir_recursive($organizationDir);
	}
}
if ($inputDirectory !== $sourceDirectory) {
	rmdir_recursive($inputDirectory);
}

foreach(scandir($sourceDirectory . 'build/') as $file) {
	if (!is_dir($sourceDirectory . 'build/' . $file) || $file === '.' || $file === '..') {
		continue;
	}
	rename($sourceDirectory . 'build/' . $file, $sourceDirectory . '/' . $file);
}
rmdir($sourceDirectory . 'build');

function rmdir_recursive($dir) {
	foreach(scandir($dir) as $file) {
		if ('.' === $file || '..' === $file) {
			continue;
		}
		if (is_dir("$dir/$file")) {
			rmdir_recursive("$dir/$file");
		} else {
			unlink("$dir/$file");
		}
	}
	rmdir($dir);
}

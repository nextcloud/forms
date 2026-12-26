<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\DB;

use OCA\Forms\Service\HeaderImageService;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @group DB
 */
class HeaderImageUsageTest extends IntegrationBase {
	protected array $users = [
		'header_alice' => 'Alice',
	];

	public function setUp(): void {
		$this->testForms = array_map(fn (string $hash): array => [
			'hash' => $hash,
			'title' => $hash,
			'description' => '',
			'owner_id' => 'header_alice',
			'access_enum' => 0,
			'created' => 12345,
			'expires' => 0,
			'state' => 0,
			'is_anonymous' => false,
			'submit_multiple' => false,
			'show_expiration' => false,
			'last_updated' => 123456789,
			'submission_message' => '',
			'file_id' => null,
			'file_format' => null,
			'questions' => [],
			'shares' => [],
			'submissions' => [],
		], ['header_party', 'header_party_described', 'header_team_100', 'header_team_1', 'header_shared']);
		parent::setUp();

		$headerImages = [
			['library' => 'usage-party.webp'],
			['library' => 'usage-party.webp', 'alt' => 'Our party'],
			['library' => 'team_100%.png'],
			['library' => 'team_1.png'],
			['url' => 'https://cloud.example.com/s/usage-party.webp', 'alt' => '"library":"usage-party.webp'],
		];
		foreach ($this->testForms as $index => $form) {
			$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->update('forms_v2_forms')
				->set('header_image_json', $qb->createNamedParameter(json_encode($headerImages[$index]), IQueryBuilder::PARAM_STR))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($form['id'], IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}
	}

	public function testCountFormsMatchesTheFileNameExactly(): void {
		$headerImageService = \OCP\Server::get(HeaderImageService::class);

		$this->assertSame(2, $headerImageService->countForms('usage-party.webp'));
		$this->assertSame(1, $headerImageService->countForms('team_100%.png'));
		$this->assertSame(1, $headerImageService->countForms('team_1.png'));
		$this->assertSame(0, $headerImageService->countForms('team%.png'));
		$this->assertSame(0, $headerImageService->countForms('usage-wedding.webp'));
	}

	public function testDeleteImageTakesItOffTheFormsShowingIt(): void {
		$headerImageService = \OCP\Server::get(HeaderImageService::class);
		$image = imagecreatetruecolor(10, 10);
		$path = tempnam(sys_get_temp_dir(), 'forms');
		imagepng($image, $path);
		$headerImageService->addImage('team_1.png', $path);
		unlink($path);

		$this->assertTrue($headerImageService->deleteImage('team_1.png'));

		$this->assertSame(0, $headerImageService->countForms('team_1.png'));
		$this->assertSame(1, $headerImageService->countForms('team_100%.png'));
		$this->assertSame(2, $headerImageService->countForms('usage-party.webp'));
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('header_image_json')
			->from('forms_v2_forms')
			->where($qb->expr()->eq('hash', $qb->createNamedParameter('header_team_1')));
		$result = $qb->executeQuery();
		$this->assertNull($result->fetchOne());
		$result->closeCursor();
	}
}

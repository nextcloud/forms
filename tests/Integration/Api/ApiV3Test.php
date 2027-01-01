<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use OCA\Forms\Constants;
use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

/**
 * @group DB
 */
class ApiV3Test extends IntegrationBase {
	private Client $http;
	private ?\OCP\Files\IRootFolder $rootFolder = null;
	private ?\OCP\Files\Folder $userFolder = null;

	protected array $users = [
		'test' => 'Test user',
	];

	/**
	 * Store Test Forms Array.
	 * Necessary as function due to object type-casting.
	 */
	private function setTestForms() {
		$this->testForms = [
			[
				'hash' => '0123456789abcdef',
				'title' => 'Title of a Form',
				'description' => 'Just a simple form.',
				'owner_id' => 'test',
				'access_enum' => 0,
				'created' => 12345,
				'expires' => 0,
				'state' => 0,
				'lockedBy' => null,
				'lockedUntil' => null,
				'is_anonymous' => false,
				'submit_multiple' => false,
				'allowEditSubmissions' => false,
				'show_expiration' => false,
				'last_updated' => 123456789,
				'submission_message' => 'Back to website',
				'file_id' => null,
				'file_format' => null,
				'allow_comments' => false,
				'questions' => [
					[
						'type' => 'short',
						'text' => 'First Question?',
						'description' => 'Please answer this.',
						'isRequired' => true,
						'name' => '',
						'order' => 1,
						'options' => [],
						'accept' => [],
						'extraSettings' => []
					],
					[
						'type' => 'multiple_unique',
						'text' => 'Second Question?',
						'description' => '',
						'isRequired' => false,
						'name' => 'city',
						'order' => 2,
						'options' => [
							[
								'text' => 'Option 1',
								'order' => 1
							],
							[
								'text' => 'Option 2',
								'order' => 2
							],
							[
								'text' => '',
								'order' => 3
							]
						],
						'accept' => [],
						'extraSettings' => [
							'shuffleOptions' => true
						]
					],
					[
						'type' => 'file',
						'text' => 'File Question?',
						'description' => '',
						'isRequired' => false,
						'name' => 'file',
						'order' => 3,
						'options' => [],
						'accept' => ['.txt'],
						'extraSettings' => [
							'allowedFileExtensions' => ['txt'],
							'maxAllowedFilesCount' => 1,
							'maxFileSize' => 1024,
						],
					],
				],
				'shares' => [
					[
						'shareType' => 0,
						'shareWith' => 'user1',
						'permissions' => ['submit', 'results'],
					],
					[
						'shareType' => 3,
						'shareWith' => 'shareHash',
						'permissions' => ['submit'],
					],
				],
				'submissions' => [
					[
						'userId' => 'user1',
						'timestamp' => 123456,
						'answers' => [
							[
								'questionIndex' => 0,
								'text' => 'This is a short answer.'
							],
							[
								'questionIndex' => 1,
								'text' => 'Option 1'
							]
						]
					],
					[
						'userId' => 'user2',
						'timestamp' => 12345,
						'answers' => [
							[
								'questionIndex' => 0,
								'text' => 'This is another short answer.'
							],
							[
								'questionIndex' => 1,
								'text' => 'Option 2'
							]
						]
					],
					[
						'userId' => 'user3',
						'timestamp' => 1234,
						'answers' => [
							[
								'questionIndex' => 0,
								'text' => ''
							]
						]
					]
				]
			],
			[
				'hash' => 'abcdefghij123456',
				'title' => 'Title of a second Form',
				'description' => '',
				'owner_id' => 'someUser',
				'access_enum' => 2,
				'created' => 12345,
				'expires' => 0,
				'state' => 0,
				'lockedBy' => null,
				'lockedUntil' => null,
				'is_anonymous' => false,
				'submit_multiple' => false,
				'allowEditSubmissions' => false,
				'show_expiration' => false,
				'last_updated' => 123456789,
				'submission_message' => '',
				'file_id' => null,
				'file_format' => null,
				'allow_comments' => false,
				'questions' => [
					[
						'type' => 'short',
						'text' => 'Third Question?',
						'description' => '',
						'isRequired' => false,
						'name' => '',
						'order' => 1,
						'options' => [],
						'accept' => [],
						'extraSettings' => []
					],
				],
				'shares' => [
					[
						'shareType' => 0,
						'shareWith' => 'test',
						'permissions' => ['results', 'results_delete'],
					],
				],
				'submissions' => [
					[
						'userId' => 'someUser',
						'timestamp' => 123456,
						'answers' => [
							[
								'questionIndex' => 0,
								'text' => 'Answer from form owner'
							]
						]
					],
				]
			],
			[
				'hash' => 'zyxwvutsrq654321',
				'title' => 'Title of a third Form',
				'description' => '',
				'owner_id' => 'test',
				'access_enum' => 2,
				'created' => 12345,
				'expires' => 0,
				'state' => 0,
				'lockedBy' => null,
				'lockedUntil' => null,
				'is_anonymous' => false,
				'submit_multiple' => false,
				'allowEditSubmissions' => false,
				'show_expiration' => false,
				'last_updated' => 123456789,
				'submission_message' => '',
				'file_id' => 12,
				'file_format' => 'csv',
				'allow_comments' => false,
				'questions' => [
					[
						'type' => 'short',
						'text' => 'Third Question?',
						'description' => '',
						'isRequired' => false,
						'name' => '',
						'order' => 1,
						'options' => [],
						'accept' => [],
						'extraSettings' => []
					],
				],
				'shares' => [
					[
						'shareType' => 0,
						'shareWith' => 'user2',
					],
				],
				'submissions' => []
			],
		];
	}

	/**
	 * Set up test environment.
	 * Writing testforms into db, preparing http request
	 */
	public function setUp(): void {
		$this->setTestForms();
		$this->users = [
			'test' => 'Test Displayname',
			'user1' => 'User No. 1',
		];

		parent::setUp();

		$this->rootFolder = \OCP\Server::get(\OCP\Files\IRootFolder::class);
		$this->userFolder = $this->rootFolder->getUserFolder('test');

		// Set up http Client
		$this->http = new Client([
			'base_uri' => 'http://localhost:8080/ocs/v2.php/apps/forms/',
			'auth' => ['test', 'test'],
			'headers' => [
				'OCS-ApiRequest' => 'true',
				'Accept' => 'application/json'
			],
		]);
	}

	public function tearDown(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach (['forms_v2_form_labels', 'forms_v2_labels'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter('test')))
				->executeStatement();
		}

		parent::tearDown();
	}

	// Small Wrapper for OCS-Response
	private function OcsResponse2Data($resp) {
		$arr = json_decode((string)$resp->getBody()->getContents(), true);
		return $arr['ocs']['data'];
	}

	// Unset Id, as we can not control it on the tests.
	private function arrayUnsetId(array $arr): array {
		foreach ($arr as $index => $elem) {
			unset($arr[$index]['id']);
		}
		return $arr;
	}

	public static function dataGetForms() {
		return [
			'getTestforms' => [
				'expected' => [
					[
						'hash' => '0123456789abcdef',
						'title' => 'Title of a Form',
						'ownerId' => 'test',
						'ownerDisplayName' => 'Test Displayname',
						'shareTypes' => [0, 3],
						'access' => ['permitAllUsers' => false, 'showToAllUsers' => false],
						'expires' => 0,
						'opens' => 0,
						'state' => 0,
						'lastUpdated' => 123456789,
						'permissions' => Constants::PERMISSION_ALL,
						'partial' => true,
						'submissionCount' => 3,
						'lockedBy' => null,
						'lockedUntil' => null,
						'favorite' => false,
						'labels' => [],
						'headerImage' => null,
						'deletedAt' => null,
						'color' => null,
					],
					[
						'hash' => 'zyxwvutsrq654321',
						'title' => 'Title of a third Form',
						'ownerId' => 'test',
						'ownerDisplayName' => 'Test Displayname',
						'shareTypes' => [0],
						'access' => ['permitAllUsers' => true, 'showToAllUsers' => true],
						'expires' => 0,
						'opens' => 0,
						'state' => 0,
						'lastUpdated' => 123456789,
						'permissions' => Constants::PERMISSION_ALL,
						'partial' => true,
						'submissionCount' => 0,
						'lockedBy' => null,
						'lockedUntil' => null,
						'favorite' => false,
						'labels' => [],
						'headerImage' => null,
						'deletedAt' => null,
						'color' => null,
					]
				]
			]
		];
	}
	/**
	 * @dataProvider dataGetForms
	 *
	 * @param array $expected
	 */
	public function testGetForms(array $expected): void {
		$resp = $this->http->request('GET', 'api/v3/forms');

		$data = $this->OcsResponse2Data($resp);
		$data = $this->arrayUnsetId($data);
		usort($data, fn (array $a, array $b): int => strcmp($a['hash'], $b['hash']));

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($expected, $data);
	}

	public static function dataGetSharedForms() {
		return [
			'getTestforms' => [
				'expected' => [
					[
						'hash' => 'abcdefghij123456',
						'title' => 'Title of a second Form',
						'ownerId' => 'someUser',
						'ownerDisplayName' => 'someUser',
						'shareTypes' => [],
						'expires' => 0,
						'opens' => 0,
						'state' => 0,
						'lastUpdated' => 123456789,
						'permissions' => [
							'results',
							'results_delete',
						],
						'partial' => true,
						'lockedBy' => null,
						'lockedUntil' => null,
						'favorite' => false,
						'labels' => [],
						'headerImage' => null,
						'deletedAt' => null,
						'color' => null,
						'submissionCount' => 1,
					],
				]
			]
		];
	}
	/**
	 * @dataProvider dataGetSharedForms
	 *
	 * @param array $expected
	 */
	public function testGetSharedForms(array $expected): void {
		$resp = $this->http->request('GET', 'api/v3/forms?type=shared');

		$data = $this->OcsResponse2Data($resp);
		$data = $this->arrayUnsetId($data);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($expected, $data);
	}

	public static function dataGetNewForm() {
		return [
			'getNewForm' => [
				'expected' => [
					// 'hash' => Some random, cannot be checked.
					'title' => '',
					'description' => '',
					'ownerId' => 'test',
					// 'created' => time() can not be checked exactly
					'access' => [
						'permitAllUsers' => false,
						'showToAllUsers' => false
					],
					'expires' => 0,
					'opens' => 0,
					'state' => 0,
					'lockedBy' => null,
					'lockedUntil' => null,
					'isAnonymous' => false,
					'submitMultiple' => false,
					'allowEditSubmissions' => false,
					'showExpiration' => false,
					// 'lastUpdated' => time() can not be checked exactly
					'canSubmit' => true,
					'permissions' => Constants::PERMISSION_ALL,
					'questions' => [],
					'shares' => [],
					'submissionCount' => 0,
					'submissionMessage' => null,
					'fileId' => null,
					'fileFormat' => null,
					'maxSubmissions' => null,
					'isMaxSubmissionsReached' => false,
					'confirmationEmailEnabled' => false,
					'confirmationEmailSubject' => null,
					'confirmationEmailBody' => null,
					'confirmationEmailQuestionId' => null,
					'allowComments' => false,
					'shuffleQuestions' => false,
					'showProgressBar' => false,
					'headerImage' => null,
					'deletedAt' => null,
					'color' => '#c37285',
					'fileTechnicalKeys' => false,
				]
			]
		];
	}
	/**
	 * @dataProvider dataGetNewForm
	 *
	 * @param array $expected
	 */
	public function testGetNewForm(array $expected): void {
		$resp = $this->http->request('POST', 'api/v3/forms');
		$data = $this->OcsResponse2Data($resp);

		// Store for deletion on tearDown
		$this->testForms[] = $data;

		// Cannot control id
		unset($data['id']);
		// Check general behaviour of hash
		$this->assertMatchesRegularExpression('/^[a-zA-Z0-9]{16}$/', $data['hash']);
		unset($data['hash']);
		// Check general behaviour of created (Created in the last 10 seconds)
		$this->assertEqualsWithDelta(time(), $data['created'], 10);
		unset($data['created']);
		// Check general behaviour of lastUpdated (Last update in the last 10 seconds)
		$this->assertEqualsWithDelta(time(), $data['lastUpdated'], 10);
		unset($data['lastUpdated']);

		$this->assertEquals(201, $resp->getStatusCode());
		$this->assertEquals($expected, $data);
	}

	public static function dataGetFullForm() {
		return [
			'getFullForm' => [
				'expected' => [
					'hash' => '0123456789abcdef',
					'title' => 'Title of a Form',
					'description' => 'Just a simple form.',
					'ownerId' => 'test',
					'created' => 12345,
					'access' => [
						'permitAllUsers' => false,
						'showToAllUsers' => false
					],
					'expires' => 0,
					'opens' => 0,
					'state' => 0,
					'lockedBy' => null,
					'lockedUntil' => null,
					'isAnonymous' => false,
					'submitMultiple' => false,
					'allowEditSubmissions' => false,
					'showExpiration' => false,
					'lastUpdated' => 123456789,
					'canSubmit' => true,
					'permissions' => Constants::PERMISSION_ALL,
					'submissionMessage' => 'Back to website',
					'questions' => [
						[
							'type' => 'short',
							'text' => 'First Question?',
							'isRequired' => true,
							'name' => '',
							'order' => 1,
							'options' => [],
							'accept' => [],
							'description' => 'Please answer this.',
							'extraSettings' => []
						],
						[
							'type' => 'multiple_unique',
							'text' => 'Second Question?',
							'isRequired' => false,
							'name' => 'city',
							'order' => 2,
							'options' => [
								[
									'text' => 'Option 1',
									'order' => 1,
									'optionType' => 'choice',
									'media' => null,
									'name' => '',
								],
								[
									'text' => 'Option 2',
									'order' => 2,
									'optionType' => 'choice',
									'media' => null,
									'name' => '',
								],
								[
									'text' => '',
									'order' => 3,
									'optionType' => 'choice',
									'media' => null,
									'name' => '',
								]
							],
							'accept' => [],
							'description' => '',
							'extraSettings' => [
								'shuffleOptions' => true,
							]
						],
						[
							'type' => 'file',
							'text' => 'File Question?',
							'isRequired' => false,
							'name' => 'file',
							'order' => 3,
							'options' => [],
							'accept' => ['.txt'],
							'description' => '',
							'extraSettings' => [
								'allowedFileExtensions' => ['txt'],
								'maxAllowedFilesCount' => 1,
								'maxFileSize' => 1024,
							],
						],
					],
					'shares' => [
						[
							'shareType' => 0,
							'shareWith' => 'user1',
							'permissions' => ['submit', 'results'],
							'displayName' => 'User No. 1'
						],
						[
							'shareType' => 3,
							'shareWith' => 'shareHash',
							'permissions' => ['submit'],
							'displayName' => ''
						],
					],
					'submissionCount' => 3,
					'fileId' => null,
					'fileFormat' => null,
					'maxSubmissions' => null,
					'isMaxSubmissionsReached' => false,
					'confirmationEmailEnabled' => false,
					'confirmationEmailSubject' => null,
					'confirmationEmailBody' => null,
					'confirmationEmailQuestionId' => null,
					'allowComments' => false,
					'shuffleQuestions' => false,
					'showProgressBar' => false,
					'headerImage' => null,
					'deletedAt' => null,
					'color' => null,
					'fileTechnicalKeys' => false,
				]
			]
		];
	}
	/**
	 * @dataProvider dataGetFullForm
	 *
	 * @param array $expected
	 */
	public function testGetFullForm(array $expected): void {
		$resp = $this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}");
		$data = $this->OcsResponse2Data($resp);

		// Cannot control ids, but check general consistency.
		foreach ($data['questions'] as $qIndex => $question) {
			$this->assertEquals($data['id'], $question['formId']);
			unset($data['questions'][$qIndex]['formId']);

			foreach ($question['options'] as $oIndex => $option) {
				$this->assertEquals($question['id'], $option['questionId']);
				$this->assertMatchesRegularExpression(self::UUID_V7, $option['correlationId']);
				unset($data['questions'][$qIndex]['options'][$oIndex]['questionId']);
				unset($data['questions'][$qIndex]['options'][$oIndex]['id']);
				unset($data['questions'][$qIndex]['options'][$oIndex]['correlationId']);
			}
			$this->assertMatchesRegularExpression(self::UUID_V7, $question['correlationId']);
			unset($data['questions'][$qIndex]['id']);
			unset($data['questions'][$qIndex]['correlationId']);
		}
		foreach ($data['shares'] as $sIndex => $share) {
			$this->assertEquals($data['id'], $share['formId']);
			unset($data['shares'][$sIndex]['formId']);
			unset($data['shares'][$sIndex]['id']);
		}
		unset($data['id']);

		// Allow a 10 second diff for lastUpdated between expectation and data
		$this->assertEqualsWithDelta($expected['lastUpdated'], $data['lastUpdated'], 10);
		unset($data['lastUpdated']);
		unset($expected['lastUpdated']);

		// Allow a 10 seconds diff for lockedUntil between expectation and data
		if (isset($data['lockedUntil'])) {
			$this->assertEqualsWithDelta($expected['lockedUntil'], $data['lockedUntil'], 10);
		}
		unset($data['lockedUntil']);
		unset($expected['lockedUntil']);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($expected, $data);
	}

	public static function dataCloneForm() {
		$fullFormExpected = self::dataGetFullForm()['getFullForm']['expected'];
		// Compared to full form expected, update changed properties
		$fullFormExpected['title'] = 'Title of a Form - Copy';
		$fullFormExpected['color'] = '#b8be68';
		$fullFormExpected['shares'] = [];
		$fullFormExpected['submissionCount'] = 0;
		// Compared to full form expected, unset unpredictable properties. These will be checked logically.
		unset($fullFormExpected['id']);
		unset($fullFormExpected['hash']);
		unset($fullFormExpected['created']);
		unset($fullFormExpected['lastUpdated']);
		foreach ($fullFormExpected['questions'] as $qIndex => $question) {
			unset($fullFormExpected['questions'][$qIndex]['formId']);
		}

		return [
			'updateFormProps' => [
				'expected' => $fullFormExpected
			]
		];
	}
	/**
	 * @dataProvider dataCloneForm
	 *
	 * @param array $expected
	 */
	public function testCloneForm(array $expected): void {
		$resp = $this->http->request('POST', "api/v3/forms?fromId={$this->testForms[0]['id']}");
		$data = $this->OcsResponse2Data($resp);

		// Store for deletion on tearDown
		$this->testForms[] = $data;

		// Cannot control ids, but check general consistency.
		foreach ($data['questions'] as $qIndex => $question) {
			$this->assertEquals($data['id'], $question['formId']);
			unset($data['questions'][$qIndex]['formId']);

			foreach ($question['options'] as $oIndex => $option) {
				$this->assertEquals($question['id'], $option['questionId']);
				$this->assertSame($this->testForms[0]['questions'][$qIndex]['options'][$oIndex]['correlationId'], $option['correlationId']);
				unset($data['questions'][$qIndex]['options'][$oIndex]['questionId']);
				unset($data['questions'][$qIndex]['options'][$oIndex]['id']);
				unset($data['questions'][$qIndex]['options'][$oIndex]['correlationId']);
			}
			$this->assertSame($this->testForms[0]['questions'][$qIndex]['correlationId'], $question['correlationId']);
			unset($data['questions'][$qIndex]['id']);
			unset($data['questions'][$qIndex]['correlationId']);
		}
		foreach ($data['shares'] as $sIndex => $share) {
			$this->assertEquals($data['id'], $share['formId']);
			unset($data['shares'][$sIndex]['formId']);
			unset($data['shares'][$sIndex]['id']);
		}
		// Check not just returning source-form (id must differ).
		$this->assertGreaterThan($this->testForms[0]['id'], $data['id']);
		unset($data['id']);

		// Check general behaviour of hash
		$this->assertMatchesRegularExpression('/^[a-zA-Z0-9]{16}$/', $data['hash']);
		unset($data['hash']);
		// Check general behaviour of created (Created in the last 10 seconds)
		$this->assertTrue(time() - $data['created'] < 10);
		unset($data['created']);
		// Check general behaviour of lastUpdated (Last update in the last 10 seconds)
		$this->assertTrue(time() - $data['lastUpdated'] < 10);
		unset($data['lastUpdated']);

		$this->assertEquals(201, $resp->getStatusCode());
		$this->assertEquals($expected, $data);
	}

	public static function dataUpdateFormProperties() {
		$fullFormExpected = self::dataGetFullForm()['getFullForm']['expected'];
		$fullFormExpected['title'] = 'This is my NEW Title!';
		$fullFormExpected['color'] = '#499aa2';
		$fullFormExpected['access'] = [
			'permitAllUsers' => true,
			'showToAllUsers' => true
		];
		$fullFormExpected['shuffleQuestions'] = true;
		return [
			'updateFormProps' => [
				'expected' => $fullFormExpected
			]
		];
	}
	/**
	 * @dataProvider dataUpdateFormProperties
	 *
	 * @param array $expected
	 */
	public function testUpdateFormProperties(array $expected): void {
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'title' => 'This is my NEW Title!',
					'access' => [
						'permitAllUsers' => true,
						'showToAllUsers' => true
					],
					'shuffleQuestions' => true,
				]
			]
		]);
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['id'], $data);

		$expected['lastUpdated'] = time();
		$expected['lockedBy'] = 'test';
		$expected['lockedUntil'] = time() + 900;

		// Check if form equals updated form.
		$this->testGetFullForm($expected);
	}

	public function testUpdateFormRejectsForbiddenKeys(): void {
		$before = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}"));

		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'id' => 999,
				],
			],
			'http_errors' => false,
		]);

		$this->assertEquals(403, $resp->getStatusCode());

		$after = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}"));
		$this->assertEquals($before, $after);
	}

	public function testUpdateFormRejectsOpeningDateAfterExpiration(): void {
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'expires' => time() + 3600,
					'opens' => time() + 7200,
				],
			],
			'http_errors' => false,
		]);

		$this->assertEquals(400, $resp->getStatusCode());

		$form = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}"));
		$this->assertEquals(0, $form['expires']);
		$this->assertEquals(0, $form['opens']);
	}

	public function testUpdateFormRejectsUnlistedKeys(): void {
		$formId = $this->testForms[0]['id'];

		$resp = $this->http->request('PATCH', "api/v3/forms/{$formId}", [
			'json' => [
				'keyValuePairs' => [
					'foo' => 'bar',
					'title' => 'Updated title',
				],
			],
			'http_errors' => false,
		]);

		$this->assertEquals(403, $resp->getStatusCode());

		$form = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$formId}"));
		$this->assertEquals('Title of a Form', $form['title']);
	}

	public function testDeleteForm() {
		$formId = $this->testForms[0]['id'];
		$resp = $this->http->request('DELETE', "api/v3/forms/{$formId}");
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($formId, $data);

		$owned = array_column($this->OcsResponse2Data($this->http->request('GET', 'api/v3/forms')), 'id');
		$this->assertNotContains($formId, $owned);
		$trashed = $this->OcsResponse2Data($this->http->request('GET', 'api/v3/forms?type=trashed'));
		$this->assertContains($formId, array_column($trashed, 'id'));
		$this->assertNotNull($this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$formId}"))['deletedAt']);

		$resp = $this->http->request('POST', "api/v3/forms/{$formId}/restore");
		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertNull($this->OcsResponse2Data($resp)['deletedAt']);
		$this->assertContains($formId, array_column($this->OcsResponse2Data($this->http->request('GET', 'api/v3/forms')), 'id'));

		$resp = $this->http->request('DELETE', "api/v3/forms/{$formId}", ['query' => ['permanent' => 'true']]);
		$this->assertEquals(200, $resp->getStatusCode());

		try {
			$this->http->request('GET', "api/v3/forms/{$formId}");
		} catch (ClientException $e) {
			$resp = $e->getResponse();
		}
		$this->assertEquals(404, $resp->getStatusCode());
	}

	public function testFavoriteForm(): void {
		$formId = $this->testForms[1]['id'];

		$resp = $this->http->request('POST', "api/v3/forms/{$formId}/favorite");
		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($formId, $this->OcsResponse2Data($resp));

		$resp = $this->http->request('GET', 'api/v3/forms?type=shared');
		$this->assertTrue($this->OcsResponse2Data($resp)[0]['favorite']);

		$resp = $this->http->request('DELETE', "api/v3/forms/{$formId}/favorite");
		$this->assertEquals(200, $resp->getStatusCode());

		$resp = $this->http->request('GET', 'api/v3/forms?type=shared');
		$this->assertFalse($this->OcsResponse2Data($resp)[0]['favorite']);
	}

	public function testFavoriteFormNotShown(): void {
		$formId = $this->testForms[1]['id'];
		$resp = $this->http->request('POST', "api/v3/forms/{$formId}/favorite");
		$this->assertEquals(200, $resp->getStatusCode());

		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('forms_v2_forms')
			->set('access_enum', $qb->createNamedParameter(Constants::FORM_ACCESS_PERMITALLUSERS, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$qb = $db->getQueryBuilder();
		$qb->delete('forms_v2_shares')
			->where($qb->expr()->eq('form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		$resp = $this->http->request('GET', 'api/v3/forms?type=shared');
		$this->assertNotContains($formId, array_column($this->OcsResponse2Data($resp), 'id'));
		$this->assertContains($formId, \OCP\Server::get(FavoriteMapper::class)->findFormIdsByUser('test'));

		try {
			$resp = $this->http->request('POST', "api/v3/forms/{$formId}/favorite");
		} catch (ClientException $e) {
			$resp = $e->getResponse();
		}
		$this->assertEquals(403, $resp->getStatusCode());
	}

	public function testFavoriteMissingForm(): void {
		try {
			$this->http->request('POST', 'api/v3/forms/999999/favorite');
		} catch (ClientException $e) {
			$resp = $e->getResponse();
		}
		$this->assertEquals(404, $resp->getStatusCode());
	}

	public function testLabelForm(): void {
		$formId = $this->testForms[1]['id'];

		$resp = $this->http->request('POST', 'api/v3/labels', ['json' => ['name' => 'Team']]);
		$this->assertEquals(201, $resp->getStatusCode());
		$team = $this->OcsResponse2Data($resp);
		$this->assertSame('Team', $team['name']);
		$events = $this->OcsResponse2Data($this->http->request('POST', 'api/v3/labels', ['json' => ['name' => 'Events']]));

		$resp = $this->http->request('PUT', "api/v3/forms/{$formId}/labels", ['json' => ['labelIds' => [$events['id'], $team['id']]]]);
		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertSame([$team['id'], $events['id']], $this->OcsResponse2Data($resp));

		$resp = $this->http->request('GET', 'api/v3/forms?type=shared');
		$this->assertSame([$team['id'], $events['id']], $this->OcsResponse2Data($resp)[0]['labels']);

		$resp = $this->http->request('PATCH', "api/v3/labels/{$team['id']}", ['json' => ['name' => 'Department']]);
		$this->assertSame('Department', $this->OcsResponse2Data($resp)['name']);

		$labels = $this->OcsResponse2Data($this->http->request('GET', 'api/v3/labels'));
		$this->assertSame(
			[['favorites', ''], ['custom', 'Department'], ['custom', 'Events'], ['owned', ''], ['shared', '']],
			array_map(fn (array $label) => [$label['type'], $label['name']], $labels),
		);
		$owned = $labels[3];

		$resp = $this->http->request('PUT', 'api/v3/labels/order', ['json' => ['labelIds' => [$owned['id'], $events['id'], $team['id']]]]);
		$this->assertSame(['owned', 'Events', 'Department'], array_slice(array_map(fn (array $label) => $label['name'] ?: $label['type'], $this->OcsResponse2Data($resp)), 0, 3));
		$resp = $this->http->request('PUT', "api/v3/labels/{$owned['id']}/collapsed", ['json' => ['collapsed' => true]]);
		$this->assertTrue($this->OcsResponse2Data($resp)['collapsed']);
		$resp = $this->http->request('GET', 'api/v3/labels');
		$this->assertSame(
			[['owned', true], ['Events', false], ['Department', false], ['favorites', false], ['shared', false]],
			array_map(fn (array $label) => [$label['name'] ?: $label['type'], $label['collapsed']], $this->OcsResponse2Data($resp)),
		);
		try {
			$this->http->request('DELETE', "api/v3/labels/{$owned['id']}");
			$this->fail('A built-in section was deleted');
		} catch (ClientException $e) {
			$this->assertEquals(400, $e->getResponse()->getStatusCode());
		}

		$resp = $this->http->request('DELETE', "api/v3/labels/{$events['id']}");
		$this->assertEquals(200, $resp->getStatusCode());
		$resp = $this->http->request('GET', 'api/v3/forms?type=shared');
		$this->assertSame([$team['id']], $this->OcsResponse2Data($resp)[0]['labels']);
	}

	public function testLabelNameUsed(): void {
		$this->http->request('POST', 'api/v3/labels', ['json' => ['name' => 'Team']]);
		try {
			$this->http->request('POST', 'api/v3/labels', ['json' => ['name' => 'team']]);
		} catch (ClientException $e) {
			$resp = $e->getResponse();
		}
		$this->assertEquals(400, $resp->getStatusCode());
	}

	public function testLabelMissingForm(): void {
		try {
			$this->http->request('PUT', 'api/v3/forms/999999/labels', ['json' => ['labelIds' => []]]);
		} catch (ClientException $e) {
			$resp = $e->getResponse();
		}
		$this->assertEquals(404, $resp->getStatusCode());
	}

	public function testRenameMissingLabel(): void {
		try {
			$this->http->request('PATCH', 'api/v3/labels/999999', ['json' => ['name' => 'Team']]);
		} catch (ClientException $e) {
			$resp = $e->getResponse();
		}
		$this->assertEquals(404, $resp->getStatusCode());
	}

	public function testDeleteFormWithSubmissions() {
		// Create a new form with a file question
		$resp = $this->http->request('POST', 'api/v3/forms');
		$formData = $this->OcsResponse2Data($resp);
		$formId = $formData['id'];

		// Add a file question
		$resp = $this->http->request('POST', "api/v3/forms/$formId/questions", [
			'json' => [
				'type' => 'file',
				'text' => 'Upload a file',
			]
		]);
		$questionData = $this->OcsResponse2Data($resp);
		$questionId = $questionData['id'];

		// Upload a file
		$uploadedFileResponse = $this->http->request('POST',
			"api/v3/forms/$formId/submissions/files/$questionId",
			[
				'multipart' => [
					[
						'name' => 'files[]',
						'contents' => 'test file content for form deletion',
						'filename' => 'test-form-delete.txt'
					]
				]
			]);

		$uploadedFileData = $this->OcsResponse2Data($uploadedFileResponse);
		$uploadedFileId = $uploadedFileData[0]['uploadedFileId'];
		$uploadToken = $uploadedFileData[0]['uploadToken'];

		// Create a submission with the file
		$resp = $this->http->request('POST', "api/v3/forms/$formId/submissions", [
			'json' => [
				'answers' => [
					$questionId => [['uploadedFileId' => $uploadedFileId, 'uploadToken' => $uploadToken]]
				]
			]
		]);
		$this->assertEquals(201, $resp->getStatusCode());

		// Delete the form
		$resp = $this->http->request('DELETE', "api/v3/forms/$formId", ['query' => ['permanent' => 'true']]);
		$deletedId = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($formId, $deletedId);

		// Verify form is deleted
		try {
			$this->http->request('GET', "api/v3/forms/$formId");
		} catch (ClientException $e) {
			$resp = $e->getResponse();
		}
		$this->assertEquals(404, $resp->getStatusCode());
	}

	public static function dataCreateNewQuestion() {
		return [
			'newQuestion' => [
				'expected' => [
					// 'formId' => 3, // Checked during test
					// 'order' => 3, // Checked during test
					'type' => 'short',
					'isRequired' => false,
					'text' => 'Already some Question?',
					'name' => '',
					'options' => [],
					'accept' => [],
					'description' => '',
					'extraSettings' => [],
				]
			],
			'emptyQuestion' => [
				'expected' => [
					// 'formId' => 3, // Checked during test
					// 'order' => 3, // Checked during test
					'type' => 'short',
					'isRequired' => false,
					'text' => '',
					'name' => '',
					'options' => [],
					'accept' => [],
					'description' => '',
					'extraSettings' => [],
				]
			]
		];
	}
	/**
	 * @dataProvider dataCreateNewQuestion
	 *
	 * @param array $expected
	 */
	public function testCreateNewQuestion(array $expected): void {
		$resp = $this->http->request('POST', "api/v3/forms/{$this->testForms[0]['id']}/questions", [
			'json' => [
				'type' => 'short',
				'text' => $expected['text']
			]
		]);
		$data = $this->OcsResponse2Data($resp);

		// Store for deletion on tearDown
		$this->testForms[0]['questions'][] = $data;

		// Check formId & order
		$this->assertEquals($this->testForms[0]['id'], $data['formId']);
		unset($data['formId']);
		$this->assertEquals(count($this->testForms[0]['questions']), $data['order']);
		unset($data['order']);
		unset($data['id']);
		$this->assertMatchesRegularExpression(self::UUID_V7, $data['correlationId']);
		unset($data['correlationId']);

		$this->assertEquals(201, $resp->getStatusCode());
		$this->assertEquals($expected, $data);
	}

	public static function dataUpdateQuestionProperties() {
		$fullFormExpected = self::dataGetFullForm()['getFullForm']['expected'];
		$fullFormExpected['questions'][0]['text'] = 'Still first Question!';
		$fullFormExpected['questions'][0]['isRequired'] = false;

		return [
			'updateQuestionProps' => [
				'fullFormExpected' => $fullFormExpected
			]
		];
	}
	/**
	 * @dataProvider dataUpdateQuestionProperties
	 *
	 * @param array $fullFormExpected
	 */
	public function testUpdateQuestionProperties(array $fullFormExpected): void {
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}/questions/{$this->testForms[0]['questions'][0]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'isRequired' => false,
					'text' => 'Still first Question!'
				]
			]
		]);
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['questions'][0]['id'], $data);

		$fullFormExpected['lastUpdated'] = time();
		$fullFormExpected['lockedBy'] = 'test';
		$fullFormExpected['lockedUntil'] = time() + 900;

		// Check if form equals updated form.
		$this->testGetFullForm($fullFormExpected);
	}

	public function testUpdateQuestionAndOptionRejectCorrelationId(): void {
		$question = $this->testForms[0]['questions'][1];
		$urls = [
			"api/v3/forms/{$this->testForms[0]['id']}/questions/{$question['id']}",
			"api/v3/forms/{$this->testForms[0]['id']}/questions/{$question['id']}/options/{$question['options'][0]['id']}",
		];
		foreach ($urls as $url) {
			$resp = $this->http->request('PATCH', $url, [
				'json' => ['keyValuePairs' => ['correlationId' => '01936b7e-0000-7000-8000-000000000001']],
				'http_errors' => false,
			]);
			$this->assertEquals(403, $resp->getStatusCode(), $url);
		}

		$data = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}"));
		$this->assertSame($question['correlationId'], $data['questions'][1]['correlationId']);
		$this->assertSame($question['options'][0]['correlationId'], $data['questions'][1]['options'][0]['correlationId']);
	}

	public function testJumpsUseCorrelationIdsAndSurviveFormCopy(): void {
		$formId = $this->testForms[0]['id'];
		$question = $this->testForms[0]['questions'][1];
		$goTo = [['option' => $question['options'][0]['correlationId'], 'target' => $this->testForms[0]['questions'][2]['correlationId']]];
		$url = "api/v3/forms/{$formId}/questions/{$question['id']}";

		foreach ([[['option' => $question['options'][0]['id'], 'target' => 'submit']], [['option' => $question['options'][0]['correlationId'], 'target' => $this->testForms[0]['questions'][2]['id']]]] as $databaseIds) {
			$resp = $this->http->request('PATCH', $url, [
				'json' => ['keyValuePairs' => ['extraSettings' => ['goTo' => $databaseIds]]],
				'http_errors' => false,
			]);
			$this->assertEquals(400, $resp->getStatusCode());
		}

		$resp = $this->http->request('PATCH', $url, [
			'json' => ['keyValuePairs' => ['extraSettings' => ['goTo' => $goTo]]],
		]);
		$this->assertEquals(200, $resp->getStatusCode());

		$copy = $this->OcsResponse2Data($this->http->request('POST', "api/v3/forms?fromId={$formId}"));
		$this->testForms[] = $copy;
		$this->assertSame($goTo, $copy['questions'][1]['extraSettings']['goTo']);
	}

	public function testUpdateQuestionRejectsSubtypeChange(): void {
		$resp = $this->http->request('POST', "api/v3/forms/{$this->testForms[0]['id']}/questions", [
			'json' => [
				'type' => 'grid',
				'subtype' => 'radio',
				'text' => 'Grid question',
			],
		]);
		$question = $this->OcsResponse2Data($resp);
		$this->testForms[0]['questions'][] = $question;
		$url = "api/v3/forms/{$this->testForms[0]['id']}/questions/{$question['id']}";

		foreach ([['questionType' => 'number'], []] as $extraSettings) {
			$resp = $this->http->request('PATCH', $url, [
				'json' => [
					'keyValuePairs' => [
						'extraSettings' => $extraSettings,
					],
				],
				'http_errors' => false,
			]);
			$this->assertEquals(403, $resp->getStatusCode());
		}

		$resp = $this->http->request('PATCH', $url, [
			'json' => [
				'keyValuePairs' => [
					'text' => 'Renamed grid question',
					'extraSettings' => ['questionType' => 'radio'],
				],
			],
		]);
		$this->assertEquals(200, $resp->getStatusCode());

		$data = $this->OcsResponse2Data($this->http->request('GET', $url));
		$this->assertEquals('Renamed grid question', $data['text']);
		$this->assertEquals(['questionType' => 'radio'], $data['extraSettings']);
	}

	public static function dataReorderQuestions() {
		$fullFormExpected = self::dataGetFullForm()['getFullForm']['expected'];
		$fullFormExpected['questions'][0]['order'] = 2;
		$fullFormExpected['questions'][1]['order'] = 1;

		// Exchange questions, as they will be returned in new order.
		$tmp = $fullFormExpected['questions'][0];
		$fullFormExpected['questions'][0] = $fullFormExpected['questions'][1];
		$fullFormExpected['questions'][1] = $tmp;

		return [
			'updateQuestionProps' => [
				'fullFormExpected' => $fullFormExpected
			]
		];
	}
	/**
	 * @dataProvider dataReorderQuestions
	 *
	 * @param array $fullFormExpected
	 */
	public function testReorderQuestions(array $fullFormExpected): void {
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}/questions", [
			'json' => [
				'newOrder' => [
					$this->testForms[0]['questions'][1]['id'],
					$this->testForms[0]['questions'][0]['id'],
					$this->testForms[0]['questions'][2]['id'],
				]
			]
		]);
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals([
			$this->testForms[0]['questions'][0]['id'] => [ 'order' => 2 ],
			$this->testForms[0]['questions'][1]['id'] => [ 'order' => 1 ],
			$this->testForms[0]['questions'][2]['id'] => [ 'order' => 3 ],
		], $data);

		$fullFormExpected['lastUpdated'] = time();
		$fullFormExpected['lockedBy'] = 'test';
		$fullFormExpected['lockedUntil'] = time() + 900;

		// Check if form equals updated form.
		$this->testGetFullForm($fullFormExpected);
	}

	public static function dataDeleteQuestion() {
		$fullFormExpected = self::dataGetFullForm()['getFullForm']['expected'];
		array_splice($fullFormExpected['questions'], 0, 1);
		$fullFormExpected['questions'][0]['order'] = 1;
		$fullFormExpected['questions'][1]['order'] = 2;

		return [
			'deleteQuestion' => [
				'fullFormExpected' => $fullFormExpected
			]
		];
	}
	/**
	 * @dataProvider dataDeleteQuestion
	 *
	 * @param array $fullFormExpected
	 */
	public function testDeleteQuestion(array $fullFormExpected) {
		$resp = $this->http->request('DELETE', "api/v3/forms/{$this->testForms[0]['id']}/questions/{$this->testForms[0]['questions'][0]['id']}");
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['questions'][0]['id'], $data);

		$fullFormExpected['lastUpdated'] = time();
		$fullFormExpected['lockedBy'] = 'test';
		$fullFormExpected['lockedUntil'] = time() + 900;

		$this->testGetFullForm($fullFormExpected);
	}

	public function testDeleteFileQuestion() {
		// Get the file question (index 2 in testForms[0])
		$fileQuestionId = $this->testForms[0]['questions'][2]['id'];

		// Delete the file question
		$resp = $this->http->request('DELETE', "api/v3/forms/{$this->testForms[0]['id']}/questions/$fileQuestionId");
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($fileQuestionId, $data);

		// Verify the question is deleted from the form
		$resp = $this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}");
		$formData = $this->OcsResponse2Data($resp);

		$questionIds = array_map(fn ($q) => $q['id'], $formData['questions']);
		$this->assertNotContains($fileQuestionId, $questionIds);
	}

	public static function dataMissingQuestion(): array {
		return [
			'deleted question' => [true],
			'unknown question' => [false],
		];
	}

	/**
	 * @dataProvider dataMissingQuestion
	 */
	public function testQuestionEndpointsRejectMissingQuestion(bool $deleted): void {
		$formId = $this->testForms[0]['id'];
		$questions = $this->testForms[0]['questions'];
		$questionId = $deleted ? $questions[1]['id'] : 2147483647;
		$optionId = $questions[1]['options'][0]['id'];
		if ($deleted) {
			$resp = $this->http->request('DELETE', "api/v3/forms/{$formId}/questions/{$questionId}");
			$this->assertEquals(200, $resp->getStatusCode());
		}
		$newOrder = $deleted ? [$questions[0]['id'], $questionId] : [$questions[0]['id'], $questionId, $questions[2]['id']];

		$requests = [
			'get question' => ['GET', "api/v3/forms/{$formId}/questions/{$questionId}", []],
			'update question' => ['PATCH', "api/v3/forms/{$formId}/questions/{$questionId}", ['json' => ['keyValuePairs' => ['text' => 'New text']]]],
			'delete question' => ['DELETE', "api/v3/forms/{$formId}/questions/{$questionId}", []],
			'clone question' => ['POST', "api/v3/forms/{$formId}/questions", ['json' => ['fromId' => $questionId]]],
			'reorder questions' => ['PATCH', "api/v3/forms/{$formId}/questions", ['json' => ['newOrder' => $newOrder]]],
			'new option' => ['POST', "api/v3/forms/{$formId}/questions/{$questionId}/options", ['json' => ['optionTexts' => ['New option']]]],
			'update option' => ['PATCH', "api/v3/forms/{$formId}/questions/{$questionId}/options/{$optionId}", ['json' => ['keyValuePairs' => ['text' => 'New text']]]],
			'delete option' => ['DELETE', "api/v3/forms/{$formId}/questions/{$questionId}/options/{$optionId}", []],
			'reorder options' => ['PATCH', "api/v3/forms/{$formId}/questions/{$questionId}/options", ['json' => ['newOrder' => [$optionId]]]],
			'upload file' => ['POST', "api/v3/forms/{$formId}/submissions/files/{$questionId}", ['multipart' => [['name' => 'files[]', 'contents' => 'test file content', 'filename' => 'test.txt']]]],
		];
		foreach ($requests as $name => [$method, $url, $options]) {
			$resp = $this->http->request($method, $url, $options + ['http_errors' => false]);
			$this->assertEquals(404, $resp->getStatusCode(), $name);
		}
	}

	public function testUploadFileRejectsNonFileQuestion(): void {
		$resp = $this->http->request('POST', "api/v3/forms/{$this->testForms[0]['id']}/submissions/files/{$this->testForms[0]['questions'][0]['id']}", [
			'multipart' => [['name' => 'files[]', 'contents' => 'test file content', 'filename' => 'test.txt']],
			'http_errors' => false,
		]);

		$this->assertEquals(400, $resp->getStatusCode());
	}

	public function testCloneQuestion() {
		$resp = $this->http->request('POST', "api/v3/forms/{$this->testForms[0]['id']}/questions?fromId=" . $this->testForms[0]['questions'][0]['id']);
		$data = $this->OcsResponse2Data($resp);
		$this->testForms[0]['questions'][] = $data;

		$this->assertEquals(201, $resp->getStatusCode());
		$this->assertNotEquals($data['id'], $this->testForms[0]['questions'][0]['id']);

		$this->assertMatchesRegularExpression(self::UUID_V7, $data['correlationId']);
		$this->assertNotEquals($this->testForms[0]['questions'][0]['correlationId'], $data['correlationId']);

		$copy = $this->testForms[0]['questions'][0];
		unset($copy['id']);
		unset($copy['order']);
		unset($copy['correlationId']);
		foreach ($copy as $key => $value) {
			$this->assertEquals($value, $data[$key]);
		}
	}

	public static function dataCreateNewOption() {
		return [
			'newOption' => [
				'expected' => [
					// 'questionId' => Done dynamically below.
					'text' => 'A new Option.',
					'order' => 4,
					// Non-grid questions default to the 'choice' option type
					// when none is provided.
					'optionType' => 'choice',
					'media' => null,
					'name' => '',
				]
			]
		];
	}
	/**
	 * @dataProvider dataCreateNewOption
	 *
	 * @param array $expected
	 */
	public function testCreateNewOption(array $expected): void {
		$resp = $this->http->request('POST', "api/v3/forms/{$this->testForms[0]['id']}/questions/{$this->testForms[0]['questions'][1]['id']}/options", [
			'json' => [
				'optionTexts' => ['A new Option.']
			]
		]);
		$data = $this->OcsResponse2Data($resp)[0];

		// Store for deletion on tearDown
		$this->testForms[0]['questions'][1]['options'][] = $data;

		// Check questionId
		$this->assertEquals($this->testForms[0]['questions'][1]['id'], $data['questionId']);
		unset($data['questionId']);
		unset($data['id']);
		$this->assertMatchesRegularExpression(self::UUID_V7, $data['correlationId']);
		unset($data['correlationId']);

		$this->assertEquals(201, $resp->getStatusCode());
		$this->assertEquals($expected, $data);
	}

	public function testCreateGridQuestionAssignsCorrelationIdsToRowsAndColumns(): void {
		$formId = $this->testForms[0]['id'];
		$question = $this->OcsResponse2Data($this->http->request('POST', "api/v3/forms/{$formId}/questions", [
			'json' => [
				'type' => 'grid',
				'subtype' => 'radio',
				'text' => 'Grid question',
			],
		]));
		$this->testForms[0]['questions'][] = $question;

		$correlationIds = [$question['correlationId']];
		foreach (['row', 'column'] as $optionType) {
			$resp = $this->http->request('POST', "api/v3/forms/{$formId}/questions/{$question['id']}/options", [
				'json' => [
					'optionTexts' => ['First ' . $optionType, 'Second ' . $optionType],
					'optionType' => $optionType,
				],
			]);
			$this->assertEquals(201, $resp->getStatusCode());
			foreach ($this->OcsResponse2Data($resp) as $option) {
				$this->assertSame($optionType, $option['optionType']);
				$correlationIds[] = $option['correlationId'];
			}
		}

		$this->assertCount(5, $correlationIds);
		foreach ($correlationIds as $correlationId) {
			$this->assertMatchesRegularExpression(self::UUID_V7, $correlationId);
		}
		$this->assertCount(5, array_unique($correlationIds));
	}

	public function testCreateNewOptionRejectsQuestionWithoutOptions(): void {
		$formId = $this->testForms[0]['id'];
		$questionId = $this->testForms[0]['questions'][0]['id'];
		$resp = $this->http->request('POST', "api/v3/forms/{$formId}/questions/{$questionId}/options", [
			'json' => [
				'optionTexts' => ['Coffee', 'Tea'],
			],
			'http_errors' => false,
		]);

		$this->assertEquals(400, $resp->getStatusCode());

		$question = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$formId}/questions/{$questionId}"));
		$this->assertSame([], $question['options']);
	}

	public function testDatePollSlotsAreOrderedAndUnique(): void {
		$resp = $this->http->request('POST', 'api/v3/forms');
		$formId = $this->OcsResponse2Data($resp)['id'];

		$resp = $this->http->request('POST', "api/v3/forms/$formId/questions", [
			'json' => [
				'type' => 'datepoll',
				'text' => 'When',
			],
		]);
		$questionId = $this->OcsResponse2Data($resp)['id'];
		$optionUrl = "api/v3/forms/$formId/questions/$questionId/options";

		$later = '1800000000';
		$earlier = '1700000000';
		$oldest = '1600000000';

		$this->http->request('POST', $optionUrl, [
			'json' => ['optionTexts' => [$later]],
		]);
		$this->http->request('POST', $optionUrl, [
			'json' => ['optionTexts' => [$earlier]],
		]);

		$options = $this->datePollOptions($formId, $questionId);
		$this->assertEquals([$earlier, $later], array_column($options, 'text'));
		$this->assertEquals([1, 2], array_column($options, 'order'));

		$duplicate = $this->http->request('POST', $optionUrl, [
			'json' => ['optionTexts' => [$later, $later]],
			'http_errors' => false,
		]);
		$this->assertEquals(400, $duplicate->getStatusCode());
		$this->assertCount(2, $this->datePollOptions($formId, $questionId));

		$sameText = $this->http->request('PATCH', "$optionUrl/{$options[0]['id']}", [
			'json' => ['keyValuePairs' => ['text' => $earlier]],
		]);
		$this->assertEquals(200, $sameText->getStatusCode());

		$taken = $this->http->request('PATCH', "$optionUrl/{$options[0]['id']}", [
			'json' => ['keyValuePairs' => ['text' => $later]],
			'http_errors' => false,
		]);
		$this->assertEquals(400, $taken->getStatusCode());

		$moved = $this->http->request('PATCH', "$optionUrl/{$options[1]['id']}", [
			'json' => ['keyValuePairs' => ['text' => $oldest]],
		]);
		$this->assertEquals(200, $moved->getStatusCode());
		$options = $this->datePollOptions($formId, $questionId);
		$this->assertEquals([$oldest, $earlier], array_column($options, 'text'));
		$this->assertEquals([1, 2], array_column($options, 'order'));

		$reordered = $this->http->request('PATCH', $optionUrl, [
			'json' => [
				'newOrder' => [$options[1]['id'], $options[0]['id']],
			],
			'http_errors' => false,
		]);
		$this->assertEquals(400, $reordered->getStatusCode());
		$this->assertEquals([$oldest, $earlier], array_column($this->datePollOptions($formId, $questionId), 'text'));

		$deleted = $this->http->request('DELETE', "$optionUrl/{$options[0]['id']}");
		$this->assertEquals(200, $deleted->getStatusCode());
		$remaining = $this->datePollOptions($formId, $questionId);
		$this->assertEquals([['text' => $earlier, 'order' => 1]], array_map(
			fn (array $option): array => ['text' => $option['text'], 'order' => $option['order']],
			$remaining,
		));

		$this->http->request('DELETE', "api/v3/forms/$formId");
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function datePollOptions(int $formId, int $questionId): array {
		$form = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/$formId"));
		foreach ($form['questions'] as $question) {
			if ($question['id'] === $questionId) {
				return $question['options'];
			}
		}

		$this->fail('Date poll question was not found');
		return [];
	}

	public static function dataUpdateOptionProperties() {
		$fullFormExpected = self::dataGetFullForm()['getFullForm']['expected'];
		$fullFormExpected['questions'][1]['options'][0]['text'] = 'New option Text.';

		return [
			'updateOptionProps' => [
				'fullFormExpected' => $fullFormExpected
			]
		];
	}
	/**
	 * @dataProvider dataUpdateOptionProperties
	 *
	 * @param array $fullFormExpected
	 */
	public function testUpdateOptionProperties(array $fullFormExpected): void {
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}/questions/{$this->testForms[0]['questions'][1]['id']}/options/{$this->testForms[0]['questions'][1]['options'][0]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'text' => 'New option Text.'
				]
			]
		]);
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['questions'][1]['options'][0]['id'], $data);

		$fullFormExpected['lastUpdated'] = time();
		$fullFormExpected['lockedBy'] = 'test';
		$fullFormExpected['lockedUntil'] = time() + 900;

		// Check if form equals updated form.
		$this->testGetFullForm($fullFormExpected);
	}

	public static function dataDeleteOption() {
		$fullFormExpected = self::dataGetFullForm()['getFullForm']['expected'];
		array_splice($fullFormExpected['questions'][1]['options'], 0, 1);

		return [
			'deleteOption' => [
				'fullFormExpected' => $fullFormExpected
			]
		];
	}
	/**
	 * @dataProvider dataDeleteOption
	 *
	 * @param array $fullFormExpected
	 */
	public function testDeleteOption(array $fullFormExpected) {
		$resp = $this->http->request('DELETE', "api/v3/forms/{$this->testForms[0]['id']}/questions/{$this->testForms[0]['questions'][1]['id']}/options/{$this->testForms[0]['questions'][1]['options'][0]['id']}");
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['questions'][1]['options'][0]['id'], $data);

		$fullFormExpected['lastUpdated'] = time();
		$fullFormExpected['lockedBy'] = 'test';
		$fullFormExpected['lockedUntil'] = time() + 900;
		$fullFormExpected['questions'][1]['options'][0]['order'] = 1;
		$fullFormExpected['questions'][1]['options'][1]['order'] = 2;

		$this->testGetFullForm($fullFormExpected);
	}

	public static function dataAddShare() {
		return [
			'addAShare' => [
				'expected' => [
					// 'formId' => Checked dynamically
					'shareType' => 0,
					'shareWith' => 'test',
					'permissions' => ['submit'],
					'displayName' => 'Test Displayname'
				]
			]
		];
	}
	/**
	 * @dataProvider dataAddShare
	 *
	 * @param array $expected
	 */
	public function testAddShare(array $expected) {
		$resp = $this->http->request('POST', "api/v3/forms/{$this->testForms[0]['id']}/shares", [
			'json' => [
				'shareType' => 0,
				'shareWith' => 'test',
				'permissions' => ['submit']
			]
		]);
		$data = $this->OcsResponse2Data($resp);

		// Store for cleanup
		$this->testForms[0]['shares'][] = $data;

		$this->assertEquals(201, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['id'], $data['formId']);
		unset($data['formId']);
		unset($data['id']);
		$this->assertEquals($expected, $data);
	}

	public static function dataUpdateShare() {
		$fullFormExpected = self::dataGetFullForm()['getFullForm']['expected'];
		$fullFormExpected['shares'][0]['permissions'] = [ Constants::PERMISSION_SUBMIT ];

		return [
			'deleteShare' => [
				'fullFormExpected' => $fullFormExpected
			]
		];
	}
	/**
	 * @dataProvider dataUpdateShare
	 *
	 * @param array $fullFormExpected
	 */
	public function testUpdateShare(array $fullFormExpected) {
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}/shares/{$this->testForms[0]['shares'][0]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'permissions' => [ Constants::PERMISSION_SUBMIT ],
				],
			],
		]);
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['shares'][0]['id'], $data);

		$fullFormExpected['lastUpdated'] = time();
		$fullFormExpected['lockedBy'] = 'test';
		$fullFormExpected['lockedUntil'] = time() + 900;

		$this->testGetFullForm($fullFormExpected);
	}

	public static function dataDeleteShare() {
		$fullFormExpected = self::dataGetFullForm()['getFullForm']['expected'];
		array_splice($fullFormExpected['shares'], 0, 1);

		return [
			'deleteShare' => [
				'fullFormExpected' => $fullFormExpected
			]
		];
	}
	/**
	 * @dataProvider dataDeleteShare
	 *
	 * @param array $fullFormExpected
	 */
	public function testDeleteShare(array $fullFormExpected) {
		$resp = $this->http->request('DELETE', "api/v3/forms/{$this->testForms[0]['id']}/shares/{$this->testForms[0]['shares'][0]['id']}");
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['shares'][0]['id'], $data);

		$fullFormExpected['lastUpdated'] = time();
		$fullFormExpected['lockedBy'] = 'test';
		$fullFormExpected['lockedUntil'] = time() + 900;

		$this->testGetFullForm($fullFormExpected);
	}

	public static function dataGetSubmissions() {
		return [
			'getSubmissions' => [
				'expected' => [
					'submissions' => [
						[
							// 'formId' => Checked dynamically
							'userId' => 'user1',
							'userDisplayName' => 'User No. 1',
							'timestamp' => 123456,
							'answers' => [
								[
									// 'submissionId' => Checked dynamically
									// 'questionId' => Checked dynamically
									'text' => 'This is a short answer.',
									'fileId' => null,
								],
								[
									// 'submissionId' => Checked dynamically
									// 'questionId' => Checked dynamically
									'text' => 'Option 1',
									'fileId' => null,
									'questionName' => 'city',
								]
							]
						],
						[
							// 'formId' => Checked dynamically
							'userId' => 'user2',
							'userDisplayName' => 'user2',
							'timestamp' => 12345,
							'answers' => [
								[
									// 'submissionId' => Checked dynamically
									// 'questionId' => Checked dynamically
									'text' => 'This is another short answer.',
									'fileId' => null,
								],
								[
									// 'submissionId' => Checked dynamically
									// 'questionId' => Checked dynamically
									'text' => 'Option 2',
									'fileId' => null,
									'questionName' => 'city'
								]
							]
						],
						[
							// 'formId' => Checked dynamically
							'userId' => 'user3',
							'userDisplayName' => 'user3',
							'timestamp' => 1234,
							'answers' => [
								[
									// 'submissionId' => Checked dynamically
									// 'questionId' => Checked dynamically
									'text' => '',
									'fileId' => null,
								]
							]
						]
					],
					'questions' => self::dataGetFullForm()['getFullForm']['expected']['questions'],
					'filteredSubmissionsCount' => 3,
				]
			]
		];
	}
	/**
	 * @dataProvider dataGetSubmissions
	 *
	 * @param array $expected
	 */
	public function testGetSubmissions(array $expected) {
		$resp = $this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}/submissions");
		$data = $this->OcsResponse2Data($resp);

		// Cannot control ids, but check general consistency.
		foreach ($data['submissions'] as $sIndex => $submission) {
			$this->assertEquals($this->testForms[0]['id'], $submission['formId']);
			unset($data['submissions'][$sIndex]['formId']);

			foreach ($submission['answers'] as $aIndex => $answer) {
				$this->assertEquals($submission['id'], $answer['submissionId']);
				$this->assertEquals($this->testForms[0]['questions'][
					$this->testForms[0]['submissions'][$sIndex]['answers'][$aIndex]['questionIndex']
				]['id'], $answer['questionId']);
				$question = current(array_filter($data['questions'], fn (array $question): bool => $question['id'] === $answer['questionId']));
				$this->assertSame($question['correlationId'], $answer['questionCorrelationId']);
				unset($data['submissions'][$sIndex]['answers'][$aIndex]['questionCorrelationId']);
				unset($data['submissions'][$sIndex]['answers'][$aIndex]['optionCorrelationId']);
				unset($data['submissions'][$sIndex]['answers'][$aIndex]['submissionId']);
				unset($data['submissions'][$sIndex]['answers'][$aIndex]['questionId']);
				unset($data['submissions'][$sIndex]['answers'][$aIndex]['id']);
			}
			$this->assertIsArray($submission['answersByKey']);
			unset($data['submissions'][$sIndex]['answersByKey']);
			unset($data['submissions'][$sIndex]['id']);
		}
		foreach ($data['questions'] as $qIndex => $question) {
			$this->assertEquals($this->testForms[0]['id'], $question['formId']);
			unset($data['questions'][$qIndex]['formId']);

			foreach ($question['options'] as $oIndex => $option) {
				$this->assertEquals($question['id'], $option['questionId']);
				$this->assertMatchesRegularExpression(self::UUID_V7, $option['correlationId']);
				unset($data['questions'][$qIndex]['options'][$oIndex]['questionId']);
				unset($data['questions'][$qIndex]['options'][$oIndex]['id']);
				unset($data['questions'][$qIndex]['options'][$oIndex]['correlationId']);
			}
			$this->assertMatchesRegularExpression(self::UUID_V7, $question['correlationId']);
			unset($data['questions'][$qIndex]['id']);
			unset($data['questions'][$qIndex]['correlationId']);
		}

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($expected, $data);
	}

	public function testDeleteSubmission() {
		// Get submissions first to find a submission ID
		$resp = $this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}/submissions");
		$data = $this->OcsResponse2Data($resp);

		$this->assertNotEmpty($data['submissions']);
		$submissionId = $data['submissions'][0]['id'];

		// Delete the submission
		$resp = $this->http->request('DELETE', "api/v3/forms/{$this->testForms[0]['id']}/submissions/$submissionId");
		$deletedId = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($submissionId, $deletedId);

		// Verify submission is deleted
		$resp = $this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}/submissions");
		$data = $this->OcsResponse2Data($resp);

		$this->assertCount(2, $data['submissions']); // Originally 3, now 2
		$submissionIds = array_map(fn ($s) => $s['id'], $data['submissions']);
		$this->assertNotContains($submissionId, $submissionIds);
	}

	public function testDeleteSubmissionWithFiles() {
		// Upload a file for the file question
		$uploadedFileResponse = $this->http->request('POST',
			"api/v3/forms/{$this->testForms[0]['id']}/submissions/files/{$this->testForms[0]['questions'][2]['id']}",
			[
				'multipart' => [
					[
						'name' => 'files[]',
						'contents' => 'test file content',
						'filename' => 'test-delete.txt'
					]
				]
			]);

		$uploadedFileData = $this->OcsResponse2Data($uploadedFileResponse);
		$uploadedFileId = $uploadedFileData[0]['uploadedFileId'];
		$uploadToken = $uploadedFileData[0]['uploadToken'];

		// Create a new submission with the file
		$resp = $this->http->request('POST', "api/v3/forms/{$this->testForms[0]['id']}/submissions", [
			'json' => [
				'answers' => [
					$this->testForms[0]['questions'][0]['id'] => ['Test Answer'],
					$this->testForms[0]['questions'][2]['id'] => [['uploadedFileId' => $uploadedFileId, 'uploadToken' => $uploadToken]]
				]
			]
		]);

		$this->assertEquals(201, $resp->getStatusCode());

		// Get the submission ID from the submissions list (newest submission is first)
		$resp = $this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}/submissions");
		$data = $this->OcsResponse2Data($resp);
		$this->assertNotEmpty($data['submissions']);
		$newSubmissionId = $data['submissions'][0]['id'];
		$this->assertNotEmpty($newSubmissionId);

		// Delete the submission
		$resp = $this->http->request('DELETE', "api/v3/forms/{$this->testForms[0]['id']}/submissions/$newSubmissionId");
		$deletedId = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($newSubmissionId, $deletedId);

		// Verify submission is deleted
		$resp = $this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}/submissions");
		$data = $this->OcsResponse2Data($resp);

		$submissionIds = array_map(fn ($s) => $s['id'], $data['submissions']);
		$this->assertNotContains($newSubmissionId, $submissionIds);
	}

	public function testLinkFile() {
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'path' => '',
					'fileFormat' => 'csv'
				]
			]
		]);
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['id'], $data);
	}

	public function testUnlinkFile() {
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[2]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'fileId' => null,
					'fileFormat' => null
				]
			]
		]);
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[2]['id'], $data);
	}

	public function testUpdateFormFromFile(): void {
		$formId = $this->testForms[0]['id'];
		$url = "api/v3/forms/{$formId}/import";
		$file = json_decode($this->http->request('GET', "api/v3/forms/{$formId}/export")->getBody()->getContents(), true);
		$file['form']['title'] = 'Updated title';
		$file['form']['questions'] = [['text' => 'Updated question'] + $file['form']['questions'][0]];
		foreach ($file['form']['questions'] as $index => $question) {
			$file['form']['questions'][$index]['extraSettings'] = (object)$question['extraSettings'];
		}
		$send = fn (array $data, string $url): ResponseInterface => $this->http->request('POST', $url, ['json' => ['content' => json_encode($file)] + $data, 'http_errors' => false]);

		$resp = $send(['dryRun' => true], $url);
		$this->assertSame(200, $resp->getStatusCode());
		$preview = $this->OcsResponse2Data($resp);
		$this->assertTrue($preview['needsConfirmation']);
		$this->assertSame(['title', 'color'], $preview['settings']);
		$this->assertSame('Title of a Form', $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$formId}"))['title']);

		$resp = $send([], $url);
		$this->assertSame(409, $resp->getStatusCode());
		$this->assertSame($preview, $this->OcsResponse2Data($resp));
		$this->assertSame(412, $send(['fingerprint' => $preview['fingerprint']], $url)->getStatusCode());

		$resp = $send(['fingerprint' => $preview['fingerprint'], 'confirmRemovals' => true], $url);
		$this->assertSame(200, $resp->getStatusCode());
		$this->assertSame($preview, $this->OcsResponse2Data($resp));
		$form = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$formId}"));
		$this->assertSame('Updated title', $form['title']);
		$this->assertSame([[$this->testForms[0]['questions'][0]['id'], 'Updated question']], array_map(static fn (array $question): array => [$question['id'], $question['text']], $form['questions']));
	}

	public function testUpdateFormFromFileIsRefused(): void {
		$formId = $this->testForms[0]['id'];
		$send = fn (string $content): ResponseInterface => $this->http->request('POST', "api/v3/forms/{$formId}/import", ['json' => ['content' => $content, 'dryRun' => true], 'http_errors' => false]);
		$content = $this->http->request('GET', "api/v3/forms/{$formId}/export")->getBody()->getContents();

		$this->assertSame(400, $send('{}')->getStatusCode());
		$set = static function (array $values) use ($formId): void {
			$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->update('forms_v2_forms')->where($qb->expr()->eq('id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)));
			foreach ($values as $column => $value) {
				$qb->set($column, $qb->createNamedParameter($value));
			}
			$qb->executeStatement();
		};
		$set(['locked_by' => 'user1', 'locked_until' => 0]);
		$this->assertSame(403, $send($content)->getStatusCode());
		$set(['locked_by' => null, 'locked_until' => null, 'state' => Constants::FORM_STATE_ARCHIVED]);
		$this->assertSame(403, $send($content)->getStatusCode());
	}

	public function testExportToCloud() {
		$resp = $this->http->request('POST', "api/v3/forms/{$this->testForms[0]['id']}/submissions/export", [
			'json' => [
				'path' => ''
			]]
		);
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals('Title of a Form (responses).csv', $data);
	}

	public function testExportSubmissionsWithSync() {
		$form = $this->testForms[0];
		$formId = $form['id'];
		$question1 = $form['questions'][0];
		$question2 = $form['questions'][1];

		// To be sure about IDs and order, let's fetch from API (newest first)
		$resp = $this->http->request('GET', "api/v3/forms/{$formId}/submissions");
		$submissionsData = $this->OcsResponse2Data($resp);
		$submissions = $submissionsData['submissions'];
		$this->assertCount(3, $submissions, 'Pre-condition: Form should have 3 submissions');

		$submission1_id = $submissions[0]['id']; // newest, user1
		$submission2_id = $submissions[1]['id']; // middle, user2
		$submission3_id = $submissions[2]['id']; // oldest, user3

		// 1. Initial Export
		$exportPath = '/Title of a Form (responses).csv';
		$this->http->request('POST', "api/v3/forms/{$formId}/submissions/export", ['json' => ['path' => '']]);

		// 2. Verify Initial Export
		$content = $this->userFolder->get($exportPath)->getContent();
		$data = array_map(str_getcsv(...), explode("\n", trim($content)));

		$this->assertCount(5, $data, 'Expected 5 rows: header, hidden-header, 3 data rows');
		// Check headers
		$this->assertStringContainsString('Submission ID', $data[0][0]);
		$this->assertStringContainsString($question1['text'], $data[0][4]);
		$this->assertStringContainsString($question2['text'], $data[0][5]);

		// Check hidden headers for IDs
		$this->assertEquals('submission_id', $data[1][0], 'Hidden header for submission ID is missing or incorrect');
		$this->assertEquals('question-id-' . $question1['id'], $data[1][4]);
		$this->assertEquals('question-id-' . $question2['id'], $data[1][5]);

		// Check data rows (oldest first: user3, user2, user1)
		$this->assertEquals($submission3_id, $data[2][0]);
		$this->assertEquals('', $data[2][4]);
		$this->assertTrue(!isset($data[2][5]) || $data[2][5] === '');

		$this->assertEquals($submission2_id, $data[3][0]);
		$this->assertEquals('This is another short answer.', $data[3][4]);
		$this->assertEquals('Option 2', $data[3][5]);

		$this->assertEquals($submission1_id, $data[4][0]);
		$this->assertEquals('This is a short answer.', $data[4][4]);
		$this->assertEquals('Option 1', $data[4][5]);

		// 3. Delete a submission and a question
		$this->http->request('DELETE', "api/v3/forms/{$formId}/submissions/{$submission1_id}");
		$this->http->request('DELETE', "api/v3/forms/{$formId}/questions/{$question1['id']}");

		// 4. Export again
		$this->http->request('POST', "api/v3/forms/{$formId}/submissions/export", ['json' => ['path' => $exportPath, 'fileFormat' => 'csv']]);

		// 5. Verify Export after deletions
		$content = $this->userFolder->get($exportPath)->getContent();
		$data = array_map(str_getcsv(...), explode("\n", trim($content)));

		$this->assertCount(4, $data, 'Expected 4 rows after deletion: header, hidden-header, 2 data rows');
		$this->assertStringNotContainsString($question1['text'], implode(',', $data[0]));
		$this->assertStringContainsString($question2['text'], $data[0][4]);

		$this->assertEquals('question-id-' . $question2['id'], $data[1][4]);
		// Check data rows (oldest first: user3, user2)
		$this->assertEquals($submission3_id, $data[2][0]);
		$this->assertTrue(!isset($data[2][4]) || $data[2][4] === ''); // No answer for q2
		$this->assertEquals($submission2_id, $data[3][0]);
		$this->assertEquals('Option 2', $data[3][4]);

		// 6. Update a submission
		$this->http->request('PUT', "api/v3/forms/{$formId}/submissions/{$submission2_id}", ['json' => ['answers' => [$question2['id'] => [$question2['options'][0]['id']]]]]);

		// 7. Export again
		$this->http->request('POST', "api/v3/forms/{$formId}/submissions/export", ['json' => ['path' => $exportPath, 'fileFormat' => 'csv']]);

		// 8. Verify export after update
		$content = $this->userFolder->get($exportPath)->getContent();
		$data = array_map(str_getcsv(...), explode("\n", trim($content)));

		$updatedRow = null;
		foreach (array_slice($data, 2) as $row) {
			if ($row[0] == $submission2_id) {
				$updatedRow = $row;
				break;
			}
		}
		$this->assertNotNull($updatedRow, 'Updated submission not found in export');
		$this->assertEquals('Option 1', $updatedRow[4]);
	}

	public static function dataDeleteSubmissions() {
		$submissionsExpected = self::dataGetSubmissions()['getSubmissions']['expected'];
		$submissionsExpected['submissions'] = [];
		$submissionsExpected['filteredSubmissionsCount'] = 0;

		return [
			'deleteSubmissions' => [
				'submissionsExpected' => $submissionsExpected
			]
		];
	}

	#[DataProvider('dataDeleteSubmissions')]
	public function testDeleteSubmissions(array $submissionsExpected) {
		$resp = $this->http->request('DELETE', "api/v3/forms/{$this->testForms[0]['id']}/submissions");
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['id'], $data);

		$this->testGetSubmissions($submissionsExpected);
	}

	public function testNewSubmission() {
		$uploadedFileResponse = $this->http->request('POST',
			"api/v3/forms/{$this->testForms[0]['id']}/submissions/files/{$this->testForms[0]['questions'][2]['id']}",
			[
				'multipart' => [
					[
						'name' => 'files[]',
						'contents' => 'hello world',
						'filename' => 'test.txt'
					]
				]
			]);

		$data = $this->OcsResponse2Data($uploadedFileResponse);
		$uploadedFileId = $data[0]['uploadedFileId'];
		$uploadToken = $data[0]['uploadToken'];

		$resp = $this->http->request('POST', "api/v3/forms/{$this->testForms[0]['id']}/submissions", [
			'json' => [
				'answers' => [
					$this->testForms[0]['questions'][0]['id'] => ['ShortAnswer!'],
					$this->testForms[0]['questions'][1]['id'] => [
						$this->testForms[0]['questions'][1]['options'][0]['id']
					],
					$this->testForms[0]['questions'][2]['id'] => [['uploadedFileId' => $uploadedFileId, 'uploadToken' => $uploadToken]]
				]
			]
		]);
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(201, $resp->getStatusCode());

		// Check stored submissions
		$resp = $this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}/submissions");
		$data = $this->OcsResponse2Data($resp);

		// Store for deletion
		$this->testForms[0]['submissions'][] = $data['submissions'][0];

		$form = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}"));
		$questionKeys = array_column($form['questions'], 'correlationId');
		$optionKey = $form['questions'][1]['options'][0]['correlationId'];

		// Check Ids
		foreach ($data['submissions'][0]['answers'] as $aIndex => $answer) {
			$this->assertEquals($data['submissions'][0]['id'], $answer['submissionId']);
			unset($data['submissions'][0]['answers'][$aIndex]['id']);
			unset($data['submissions'][0]['answers'][$aIndex]['submissionId']);

			if (isset($answer['fileId'])) {
				$this->assertIsNumeric($answer['fileId'], 'fileId should be numeric.');
				$this->assertGreaterThan(0, $answer['fileId'], 'fileId should be greater than 0.');
				unset($data['submissions'][0]['answers'][$aIndex]['fileId']);
			}
		}
		unset($data['submissions'][0]['id']);
		// Check general behaviour of timestamp (Insert in the last 10 seconds)
		$this->assertTrue(time() - $data['submissions'][0]['timestamp'] < 10);
		unset($data['submissions'][0]['timestamp']);

		$this->assertEquals([
			'userId' => 'test',
			'userDisplayName' => 'Test Displayname',
			'formId' => $this->testForms[0]['id'],
			'answers' => [
				[
					'questionId' => $this->testForms[0]['questions'][0]['id'],
					'text' => 'ShortAnswer!',
					'fileId' => null,
					'questionCorrelationId' => $questionKeys[0],
				],
				[
					'questionId' => $this->testForms[0]['questions'][1]['id'],
					'text' => 'Option 1',
					'fileId' => null,
					'questionName' => 'city',
					'questionCorrelationId' => $questionKeys[1],
					'optionCorrelationId' => $optionKey,
				],
				[
					'questionId' => $this->testForms[0]['questions'][2]['id'],
					'text' => 'test.txt',
					'questionName' => 'file',
					'questionCorrelationId' => $questionKeys[2],
				],
			],
			'answersByKey' => [
				$questionKeys[0] => ['ShortAnswer!'],
				'city' => [$optionKey],
				'file' => ['test.txt'],
			],
		], $data['submissions'][0]);
	}

	public function testUpdateFormOpeningDateAfter2038(): void {
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'opens' => 2200000000,
				],
			],
		]);
		$this->assertEquals(200, $resp->getStatusCode());

		$form = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}"));
		$this->assertEquals(2200000000, $form['opens']);
	}

	public function testQuestionsHiddenBeforeOpeningDate() {
		$formId = $this->testForms[2]['id'];
		$resp = $this->http->request('PATCH', "api/v3/forms/{$formId}", [
			'json' => [
				'keyValuePairs' => [
					'opens' => time() + 3600,
				],
			],
		]);
		$this->assertEquals(200, $resp->getStatusCode());

		$owner = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$formId}"));
		$this->assertCount(1, $owner['questions']);

		// user2 only has the default submit permission
		$userManager = \OCP\Server::get(IUserManager::class);
		$user2 = $userManager->get('user2') ?? $userManager->createUser('user2', 'user2');
		try {
			$respondent = new Client([
				'base_uri' => 'http://localhost:8080/ocs/v2.php/apps/forms/',
				'auth' => ['user2', 'user2'],
				'headers' => [
					'OCS-ApiRequest' => 'true',
					'Accept' => 'application/json'
				],
				'http_errors' => false,
			]);

			$form = $this->OcsResponse2Data($respondent->request('GET', "api/v3/forms/{$formId}"));
			$this->assertSame([], $form['questions']);

			$resp = $respondent->request('GET', "api/v3/forms/{$formId}/questions");
			$this->assertEquals(403, $resp->getStatusCode());

			$questionId = $this->testForms[2]['questions'][0]['id'];
			$resp = $respondent->request('GET', "api/v3/forms/{$formId}/questions/{$questionId}");
			$this->assertEquals(403, $resp->getStatusCode());
		} finally {
			$user2->delete();
		}
	}

	public function testNewSubmissionBeforeOpeningDate() {
		$opens = time() + 3600;
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'opens' => $opens,
				],
			],
		]);
		$this->assertEquals(200, $resp->getStatusCode());

		$form = $this->OcsResponse2Data($this->http->request('GET', "api/v3/forms/{$this->testForms[0]['id']}"));
		$this->assertEquals($opens, $form['opens']);

		$resp = $this->http->request('POST', "api/v3/forms/{$this->testForms[0]['id']}/submissions", [
			'json' => [
				'answers' => [
					$this->testForms[0]['questions'][0]['id'] => ['ShortAnswer!'],
				],
			],
			'http_errors' => false,
		]);

		$this->assertEquals(403, $resp->getStatusCode());
	}

	public static function dataDeleteSingleSubmission() {
		$submissionsExpected = self::dataGetSubmissions()['getSubmissions']['expected'];
		array_splice($submissionsExpected['submissions'], 0, 1);

		return [
			'deleteSingleSubmission' => [
				'submissionsExpected' => $submissionsExpected
			]
		];
	}
	/**
	 * @dataProvider dataDeleteSingleSubmission
	 *
	 * @param array $submissionsExpected
	 */
	public function testDeleteSingleSubmission(array $submissionsExpected) {
		$submissionsExpected['filteredSubmissionsCount'] -= 1;
		$resp = $this->http->request('DELETE', "api/v3/forms/{$this->testForms[0]['id']}/submissions/{$this->testForms[0]['submissions'][0]['id']}");
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals($this->testForms[0]['submissions'][0]['id'], $data);

		$this->testGetSubmissions($submissionsExpected);
	}

	/**
	 * Test transfer owner endpoint for form
	 *
	 * Keep this test at the end as it might break other tests
	 */
	public function testTransferOwner() {
		$resp = $this->http->request('PATCH', "api/v3/forms/{$this->testForms[0]['id']}", [
			'json' => [
				'keyValuePairs' => [
					'ownerId' => 'user1',
				]
			]
		]);
		$data = $this->OcsResponse2Data($resp);

		$this->assertEquals(200, $resp->getStatusCode());
		$this->assertEquals('user1', $data);
	}

	/**
	 * Test editing submissions with RESULTS_DELETE permission
	 */
	public function testUpdateSubmission_formOwnerEditsOthersSubmission() {
		// Test that a user with RESULTS_DELETE permission (but not owner) can edit another user's submission
		// Form 1 is owned by 'someUser' but shared with 'test' (the auth user) with RESULTS_DELETE permission
		$formId = $this->testForms[1]['id'];
		$submissionId = $this->testForms[1]['submissions'][0]['id'];

		// Update the submission as 'test' who has RESULTS_DELETE permission via share
		$resp = $this->http->request('PUT', "api/v3/forms/{$formId}/submissions/{$submissionId}", [
			'json' => [
				'answers' => [
					$this->testForms[1]['questions'][0]['id'] => ['Edited by RESULTS_DELETE user'],
				]
			]
		]);

		// Should succeed - 'test' has RESULTS_DELETE permission via share
		$this->assertEquals(200, $resp->getStatusCode());
		$data = $this->OcsResponse2Data($resp);
		$this->assertEquals($submissionId, $data);
	}

	/**
	 * Test that form owner can edit submissions when allowEditSubmissions is enabled
	 */
	public function testUpdateSubmission_userEditsOwnSubmission() {
		// Form 0 is owned by 'test' - test form owner editing with allowEditSubmissions=true
		$formId = $this->testForms[0]['id'];

		// Enable allowEditSubmissions on the form
		$resp = $this->http->request('PATCH', "api/v3/forms/{$formId}", [
			'json' => [
				'keyValuePairs' => [
					'allowEditSubmissions' => true,
				]
			]
		]);
		$this->assertEquals(200, $resp->getStatusCode());

		// Form owner should be able to edit submission with allowEditSubmissions=true
		$submissionId = $this->testForms[0]['submissions'][0]['id'];

		$resp = $this->http->request('PUT', "api/v3/forms/{$formId}/submissions/{$submissionId}", [
			'json' => [
				'answers' => [
					$this->testForms[0]['questions'][0]['id'] => ['Edited with allowEditSubmissions=true'],
				]
			]
		]);

		// Should succeed - form owner always has permission
		$this->assertEquals(200, $resp->getStatusCode());
		$data = $this->OcsResponse2Data($resp);
		$this->assertEquals($submissionId, $data);
	}

	/**
	 * Test that form owner can edit even when allowEditSubmissions is disabled
	 */
	public function testUpdateSubmission_userCannotEditWhenDisabled() {
		// Form 0 is owned by 'test' - test form owner can always edit
		$formId = $this->testForms[0]['id'];

		// Disable allowEditSubmissions on the form
		$resp = $this->http->request('PATCH', "api/v3/forms/{$formId}", [
			'json' => [
				'keyValuePairs' => [
					'allowEditSubmissions' => false,
				]
			]
		]);
		$this->assertEquals(200, $resp->getStatusCode());

		// Form owner should still be able to edit even with allowEditSubmissions=false
		$submissionId = $this->testForms[0]['submissions'][0]['id'];

		$resp = $this->http->request('PUT', "api/v3/forms/{$formId}/submissions/{$submissionId}", [
			'json' => [
				'answers' => [
					$this->testForms[0]['questions'][0]['id'] => ['Owner always can edit'],
				]
			]
		]);

		// Should succeed - form owner always has permission regardless of flag
		$this->assertEquals(200, $resp->getStatusCode());
		$data = $this->OcsResponse2Data($resp);
		$this->assertEquals($submissionId, $data);
	}
};

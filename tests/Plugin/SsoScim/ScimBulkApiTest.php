<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SsoScim;

use iikiti\Extension\SsoScim\Dto\ScimClientContext;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Exception\ScimException;
use iikiti\Extension\SsoScim\Security\ScimRateLimiter;
use iikiti\Extension\SsoScim\Service\ScimBulkApi;
use iikiti\Extension\SsoScim\Service\ScimGroupApi;
use iikiti\Extension\SsoScim\Service\ScimUserApi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class ScimBulkApiTest extends TestCase
{
	public function testResolvesForwardBulkIdReferenceAndTopologicalOrder(): void
	{
		$userApi = $this->createMock(ScimUserApi::class);
		$userApi->expects(self::once())->
			method('createUser')->
			willReturn([
				'data' => ['id' => 'scim-user-1', 'meta' => ['location' => 'https://x.test/api/scim/v2/Users/scim-user-1']],
				'etag' => 'W/"u1"',
			]);

		$groupApi = $this->createMock(ScimGroupApi::class);
		$groupApi->expects(self::once())->
			method('createGroup')->
			with(
				self::anything(),
				self::callback(static fn (array $data): bool => 'scim-user-1' === ($data['members'][0]['value'] ?? null)),
				self::anything(),
			)->
			willReturn([
				'data' => ['id' => 'scim-group-1', 'meta' => ['location' => 'https://x.test/api/scim/v2/Groups/scim-group-1']],
				'etag' => 'W/"g1"',
			]);

		$bulk = new ScimBulkApi($userApi, $groupApi, new ScimRateLimiter(new ArrayAdapter()));
		$ctx = $this->makeContext();

		// Group references bulkId:u1 which appears AFTER it in the payload.
		$resp = $bulk->process($ctx, [
			'schemas' => [ScimBulkApi::BULK_REQUEST_SCHEMA],
			'Operations' => [
				[
					'method' => 'POST',
					'path' => '/Groups',
					'bulkId' => 'g1',
					'data' => ['displayName' => 'Eng', 'members' => [['value' => 'bulkId:u1']]],
				],
				[
					'method' => 'POST',
					'path' => '/Users',
					'bulkId' => 'u1',
					'data' => ['userName' => 'alice@example.com'],
				],
			],
		], 'https://x.test/api/scim/v2');

		self::assertCount(2, $resp['Operations']);
		self::assertSame('201', $resp['Operations'][0]['status']);
		self::assertSame('201', $resp['Operations'][1]['status']);
	}

	public function testRefusesNestedBulkPath(): void
	{
		$bulk = new ScimBulkApi(
			self::createStub(ScimUserApi::class),
			self::createStub(ScimGroupApi::class),
			new ScimRateLimiter(new ArrayAdapter()),
		);

		$this->expectException(ScimException::class);
		$bulk->process($this->makeContext(), [
			'schemas' => [ScimBulkApi::BULK_REQUEST_SCHEMA],
			'Operations' => [
				['method' => 'POST', 'path' => '/Bulk', 'bulkId' => 'b1', 'data' => []],
			],
		], 'https://x.test/api/scim/v2');
	}

	public function testReportsCycleAs409OnAffectedOperationsOnly(): void
	{
		$bulk = new ScimBulkApi(
			self::createStub(ScimUserApi::class),
			self::createStub(ScimGroupApi::class),
			new ScimRateLimiter(new ArrayAdapter()),
		);

		$resp = $bulk->process($this->makeContext(), [
			'schemas' => [ScimBulkApi::BULK_REQUEST_SCHEMA],
			'Operations' => [
				['method' => 'POST', 'path' => '/Groups', 'bulkId' => 'a', 'data' => ['members' => [['value' => 'bulkId:b']]]],
				['method' => 'POST', 'path' => '/Groups', 'bulkId' => 'b', 'data' => ['members' => [['value' => 'bulkId:a']]]],
			],
		], 'https://x.test/api/scim/v2');

		self::assertSame('409', $resp['Operations'][0]['status']);
		self::assertSame('409', $resp['Operations'][1]['status']);
	}

	public function testRejectsNonListOperationsObject(): void
	{
		$bulk = new ScimBulkApi(
			self::createStub(ScimUserApi::class),
			self::createStub(ScimGroupApi::class),
			new ScimRateLimiter(new ArrayAdapter()),
		);

		$this->expectException(ScimException::class);
		$bulk->process($this->makeContext(), [
			'schemas' => [ScimBulkApi::BULK_REQUEST_SCHEMA],
			'Operations' => ['bad' => ['method' => 'POST', 'path' => '/Users', 'bulkId' => 'u1']],
		], 'https://x.test/api/scim/v2');
	}

	private function makeContext(): ScimClientContext
	{
		$client = new ScimClient(0, 'Test', str_repeat('a', 64), 'scim1_test');
		$ref = new \ReflectionProperty(ScimClient::class, 'id');
		$ref->setValue($client, 1);

		return new ScimClientContext($client, 1, 0);
	}
}

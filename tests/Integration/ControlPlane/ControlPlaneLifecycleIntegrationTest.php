<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\ControlPlane;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ControlPlane\Settings\ProjectedSettingsRepository;
use iikiti\CMS\ControlPlane\Transport\NonceReplayGuard;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ControlPlaneLifecycleIntegrationTest extends KernelTestCase
{
	private Connection $connection;
	private DatabaseTableNameResolver $tableNames;

	protected function setUp(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		$this->connection = $container->get(Connection::class);
		$this->tableNames = $container->get(DatabaseTableNameResolver::class);
		$this->connection->beginTransaction();
	}

	protected function tearDown(): void
	{
		if ($this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		parent::tearDown();
	}

	public function testNonceReplayGuardConsumesOnceAndRejectsDuplicates(): void
	{
		$guard = new NonceReplayGuard($this->connection, $this->tableNames);

		self::assertTrue($guard->consumeRequestNonce('runtime-test', 'nonce-unique-0001'));
		self::assertFalse($guard->consumeRequestNonce('runtime-test', 'nonce-unique-0001'));
		self::assertTrue($guard->consumeSsoJti('01950000-0000-7000-8000-000000000777'));
		self::assertFalse($guard->consumeSsoJti('01950000-0000-7000-8000-000000000777'));
	}

	public function testProjectedSettingsMonotonicVersionAndStaleNamespacePruning(): void
	{
		$linkTable = $this->tableNames->resolve('runtime_control_plane_link');
		$nowSql = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$this->connection->executeStatement(sprintf('DELETE FROM %s', $linkTable));
		$this->connection->insert($linkTable, [
			'id' => 1,
			'control_plane_url' => 'https://cp.example.com',
			'control_plane_public_keys_json' => '{}',
			'site_uuid' => '01950000-0000-7000-8000-000000000001',
			'runtime_uuid' => '01950000-0000-7000-8000-000000000002',
			'runtime_ed25519_public_key' => 'pk',
			'runtime_x25519_public_key' => 'xpk',
			'runtime_private_keys_sealed' => 'k1:v1.sealed',
			'plugin_policy_mode' => 'managed',
			'last_settings_version' => 0,
			'enrolled_at' => $nowSql,
		]);

		$repo = new ProjectedSettingsRepository($this->connection, $this->tableNames);

		self::assertTrue($repo->applyProjection(2, [
			'ns.keep' => ['payload' => ['a' => 1], 'etag' => 'W/"v2-keep"'],
			'ns.remove' => ['payload' => ['b' => 2], 'etag' => 'W/"v2-remove"'],
		]));
		// Stale/replayed version must be rejected.
		self::assertFalse($repo->applyProjection(2, [
			'ns.keep' => ['payload' => ['a' => 999], 'etag' => 'W/"v2-stale"'],
		]));
		self::assertFalse($repo->applyProjection(1, [
			'ns.keep' => ['payload' => ['a' => 999], 'etag' => 'W/"v1-stale"'],
		]));

		// Newer projection omits ns.remove -> must prune ns.remove.
		self::assertTrue($repo->applyProjection(3, [
			'ns.keep' => ['payload' => ['a' => 3], 'etag' => 'W/"v3-keep"'],
		]));

		$kept = $repo->findByNamespace('ns.keep');
		self::assertNotNull($kept);
		self::assertSame(3, $kept['payload']['a']);
		self::assertNull($repo->findByNamespace('ns.remove'));
	}
}

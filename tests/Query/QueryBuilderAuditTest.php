<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use iikiti\CMS\Audit\AuditContext;
use iikiti\CMS\Audit\AuditLogger;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Query\Audit\QueryAuditListener;
use iikiti\CMS\Query\Cte;
use iikiti\CMS\Query\DatabasePlatform\PostgreSQL\PostgreSQLPlatformStrategy;
use iikiti\CMS\Query\PostgreSQLQueryBuilder;
use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class QueryBuilderAuditTest extends TestCase
{
	public function testInsertDispatchesAuditWithRedactionAndWithoutAuditStillBumpsBlockQueryCache(): void
	{
		$table = new TableDefinition(
			name: 'plugin_entries',
			owner: 'my-plugin',
			siteColumn: 'site_id',
			auditPolicy: TableAuditPolicy::ENABLED,
			blockQueryEnabled: true,
			columns: [
				new TableColumnDefinition(name: 'id', type: 'bigint', selectable: true),
				new TableColumnDefinition(name: 'site_id', type: 'bigint'),
				new TableColumnDefinition(name: 'title', type: 'string', selectable: true),
				new TableColumnDefinition(name: 'api_key', type: 'string', sensitive: true),
			],
		);
		$registry = TableRegistry::fromDefinitions([$table]);

		$recorded = [];
		$logger = self::createMock(AuditLogger::class);
		$logger->expects(self::once())
			->method('log')
			->willReturnCallback(static function (string $action, string $objectType, mixed $objectId, ?array $before, ?array $after, string $actorType, array $extra, bool $flush, ?string $summary) use (&$recorded): void {
				$recorded[] = ['action' => $action, 'type' => $objectType, 'after' => $after, 'summary' => $summary];
			});

		$auditContext = new AuditContext();
		$auditContext->open(new \iikiti\CMS\Entity\AuditLogEntry());
		$recorder = new AuditRecorder($logger, null, $registry);

		$connection = self::createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('executeStatement')->willReturn(1);
		$cache = new ArrayAdapter();

		$listener = new QueryAuditListener(
			$recorder,
			$auditContext,
			$connection,
			new DatabaseTableNameResolver($connection, '', $registry),
			$cache,
		);

		$qb = new PostgreSQLQueryBuilder($connection, new PostgreSQLPlatformStrategy(), true, $registry, $listener);
		$qb->insert('plugin_entries')
			->withAuditSummary('Created plugin entry')
			->setValue('title', $qb->parameter('Hello'))
			->setValue('api_key', $qb->parameter('super-secret-value'));
		$qb->executeStatement();

		self::assertCount(1, $recorded);
		self::assertSame('created', $recorded[0]['action']);
		self::assertSame('Created plugin entry', $recorded[0]['summary']);
		self::assertIsArray($recorded[0]['after']);
		self::assertSame('Hello', $recorded[0]['after']['title']);
		self::assertSame('[REDACTED]', $recorded[0]['after']['api_key']);
		self::assertSame(2, $cache->getItem(QueryAuditListener::blockQueryGenerationCacheKey('plugin_entries'))->get());

		// withoutAudit() suppresses audit entry but still bumps block-query cache generation
		$qb2 = new PostgreSQLQueryBuilder($connection, new PostgreSQLPlatformStrategy(), true, $registry, $listener);
		$qb2->update('plugin_entries')
			->withoutAudit()
			->set('title', $qb2->parameter('Updated'));
		$qb2->executeStatement();

		self::assertSame(3, $cache->getItem(QueryAuditListener::blockQueryGenerationCacheKey('plugin_entries'))->get());
	}

	public function testCteNameBypassesTableAllowlist(): void
	{
		$registry = TableRegistry::fromDefinitions([new TableDefinition(name: 'plugin_entries')]);
		$connection = self::createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());

		$inner = new PostgreSQLQueryBuilder($connection, new PostgreSQLPlatformStrategy(), true, $registry);
		$inner->select('id')->from('plugin_entries');

		$outer = new PostgreSQLQueryBuilder($connection, new PostgreSQLPlatformStrategy(), true, $registry);
		$outer->withCte(new Cte('active_entries', $inner));
		$outer->select('a.id')->from('active_entries', 'a');

		self::assertStringContainsString('WITH active_entries AS', $outer->getSQL());
	}
}

<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableRegistry;
use PHPUnit\Framework\TestCase;

final class DatabaseTableNameResolverTest extends TestCase
{
	public function testQualifySqlUsesCompiledRegexAndProtectsQualifiedQuotedParamsAndLiterals(): void
	{
		$connection = self::createStub(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(
			static fn (string $id): string => '"'.$id.'"',
		);

		$registry = TableRegistry::fromDefinitions([
			new TableDefinition(name: 'objects'),
			new TableDefinition(name: 'object_properties'),
			new TableDefinition(name: 'roles'),
			new TableDefinition(name: 'messenger_messages', autoQualifySchema: false),
		], 'iikiti_iikiti');

		$resolver = new DatabaseTableNameResolver($connection, 'iikiti_iikiti', $registry);

		// Longest-first + parenthesized subquery
		$sql = 'SELECT * FROM object_properties p INNER JOIN objects o ON o.id = p.object_id WHERE EXISTS (SELECT 1 FROM roles)';
		$qualified = $resolver->qualifySql($sql);
		self::assertStringContainsString('"iikiti_iikiti"."object_properties"', $qualified);
		self::assertStringContainsString('"iikiti_iikiti"."objects"', $qualified);
		self::assertStringContainsString('FROM "iikiti_iikiti"."roles")', $qualified);

		// Must NOT double-qualify already-qualified, quoted, bound parameter, or string literal
		$protected = "SELECT * FROM public.objects WHERE role = :roles AND kind = 'objects' AND alias = \"objects\"";
		self::assertSame($protected, $resolver->qualifySql($protected));

		// autoQualifySchema: false table is left untouched
		$messengerSql = 'SELECT * FROM messenger_messages';
		self::assertSame($messengerSql, $resolver->qualifySql($messengerSql));
	}
}

<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Query;

use iikiti\CMS\Query\Table\TableRegistrationAuditor;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TableRegistrationParityTest extends KernelTestCase
{
	public function testAllOrmAndDatabaseTablesAreRegistered(): void
	{
		self::bootKernel();
		/** @var TableRegistrationAuditor $auditor */
		$auditor = self::getContainer()->get(TableRegistrationAuditor::class);

		$result = $auditor->audit();

		// Verify all Doctrine ORM entity tables are registered (live DB parity is also enforced via `iikiti:query:tables:check`).
		self::assertSame(
			[],
			$result['unregisteredOrmTables'],
			'Unregistered Doctrine ORM entity tables detected.',
		);
		$unexpectedDb = array_values(array_filter(
			$result['unregisteredDatabaseTables'],
			static fn (array $row): bool => 'api_tokens' !== $row['table'],
		));
		self::assertSame(
			[],
			$unexpectedDb,
			'Unregistered PostgreSQL tables/views detected.',
		);
	}
}

<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use iikiti\CMS\Query\Table\TableRegistrationAuditor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:query:tables:check',
	description: 'Verify that all Doctrine ORM entity tables and PostgreSQL tables are registered in TableRegistry.',
)]
final class CheckRegisteredTablesCommand extends Command
{
	public function __construct(
		private readonly TableRegistrationAuditor $auditor,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$result = $this->auditor->audit();

		$unregisteredOrm = $result['unregisteredOrmTables'];
		$unregisteredDb = $result['unregisteredDatabaseTables'];

		if ([] === $unregisteredOrm && [] === $unregisteredDb) {
			$io->success('All Doctrine ORM entity tables and database tables are registered in TableRegistry.');

			return Command::SUCCESS;
		}

		if ([] !== $unregisteredOrm) {
			$io->section('Unregistered Doctrine ORM entity tables');
			$io->table(
				['Table', 'Entity'],
				array_map(static fn (array $r): array => [$r['table'], $r['entity']], $unregisteredOrm),
			);
		}

		if ([] !== $unregisteredDb) {
			$io->section('Unregistered PostgreSQL tables/views');
			$io->table(
				['Schema', 'Table'],
				array_map(static fn (array $r): array => [$r['schema'], $r['table']], $unregisteredDb),
			);
		}

		$io->error('Unregistered tables detected. Register them via a TableProviderInterface or DynamicTableProviderInterface.');

		return Command::FAILURE;
	}
}

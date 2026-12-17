<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Command;

use iikiti\Extension\Telemetry\Api\TelemetryAdminApi;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:telemetry:indexes',
	description: 'Shows partition-aware PostgreSQL index inventory, usage stats, and unused/redundant candidates.',
)]
final class TelemetryIndexesCommand extends Command
{
	public function __construct(
		private readonly TelemetryAdminApi $api,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('table', null, InputOption::VALUE_REQUIRED, 'Filter by logical root table name.')->
			addOption('owner', null, InputOption::VALUE_REQUIRED, 'Filter by owner (core or plugin slug).')->
			addOption('unused-only', null, InputOption::VALUE_NONE, 'Show only unused index candidates (idx_scan = 0).')->
			addOption('json', null, InputOption::VALUE_NONE, 'Output raw JSON.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$table = $input->getOption('table');
		$owner = $input->getOption('owner');
		$unusedOnly = true === $input->getOption('unused-only');

		$data = $this->api->getIndexes(
			is_string($table) && '' !== $table ? $table : null,
			is_string($owner) && '' !== $owner ? $owner : null,
			$unusedOnly,
		);

		if (true === $input->getOption('json')) {
			$output->writeln(json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		$io->title(sprintf('PostgreSQL Index Inventory (schema: %s)', (string) ($data['schema'] ?: 'unknown')));
		if (true === ($data['stats_age_warning'] ?? false)) {
			$io->warning('PostgreSQL statistics age is under 7 days (or unknown); treat unused index candidates with caution.');
		}

		/** @var list<array<string,mixed>> $indexes */
		$indexes = is_array($data['indexes'] ?? null) ? $data['indexes'] : [];
		if ([] === $indexes) {
			$io->note('No matching indexes found.');

			return Command::SUCCESS;
		}

		$rows = [];
		foreach ($indexes as $idx) {
			/** @var list<string> $cols */
			$cols = is_array($idx['key_columns'] ?? null) ? $idx['key_columns'] : [];
			$rows[] = [
				(string) $idx['table_name'],
				(string) $idx['index_name'],
				(string) $idx['access_method'],
				implode(', ', $cols),
				(string) $idx['idx_scan'],
				(string) round(((int) $idx['size_bytes']) / 1024, 1).' KB',
				true === ($idx['is_unused_candidate'] ?? false) ? 'unused' : 'active',
			];
		}
		$io->table(['Table', 'Index', 'Method', 'Columns', 'Scans', 'Size', 'Status'], $rows);

		return Command::SUCCESS;
	}
}

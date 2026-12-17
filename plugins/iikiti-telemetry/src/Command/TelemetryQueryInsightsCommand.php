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
	name: 'iikiti:telemetry:query-insights',
	description: 'Shows aggregated SQL query patterns, index coverage, and advisory CREATE INDEX DDL.',
)]
final class TelemetryQueryInsightsCommand extends Command
{
	public function __construct(
		private readonly TelemetryAdminApi $api,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('days', null, InputOption::VALUE_REQUIRED, 'Lookback window in days (1-14).', '7')->
			addOption('table', null, InputOption::VALUE_REQUIRED, 'Filter by primary table name.')->
			addOption('owner', null, InputOption::VALUE_REQUIRED, 'Filter by owner (core or plugin slug).')->
			addOption('uncovered-only', null, InputOption::VALUE_NONE, 'Show only uncovered query shapes.')->
			addOption('limit', null, InputOption::VALUE_REQUIRED, 'Max shapes to display (1-200).', '50')->
			addOption('json', null, InputOption::VALUE_NONE, 'Output raw JSON.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$days = (int) $input->getOption('days');
		$table = $input->getOption('table');
		$owner = $input->getOption('owner');
		$coverage = true === $input->getOption('uncovered-only') ? 'uncovered' : null;
		$limit = (int) $input->getOption('limit');

		$data = $this->api->getQueryInsights(
			$days,
			is_string($table) && '' !== $table ? $table : null,
			is_string($owner) && '' !== $owner ? $owner : null,
			$coverage,
			$limit,
		);

		if (true === $input->getOption('json')) {
			$output->writeln(json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		$io->title(sprintf('Query Pattern Insights (last %d days)', (int) $data['window_days']));
		if (false === ($data['query_telemetry_enabled'] ?? false)) {
			$io->warning('Query pattern telemetry is currently disabled in Telemetry Settings.');
		}

		/** @var list<array<string,mixed>> $shapes */
		$shapes = is_array($data['shapes'] ?? null) ? $data['shapes'] : [];
		if ([] === $shapes) {
			$io->note('No query patterns recorded for the selected window.');

			return Command::SUCCESS;
		}

		$rows = [];
		foreach ($shapes as $s) {
			$rows[] = [
				(string) $s['primary_table'],
				(string) $s['owner'],
				(string) $s['operation'],
				(string) $s['total_count'],
				(string) $s['slow_count'],
				(string) $s['avg_duration_ms'].' ms',
				(string) $s['coverage'],
			];
		}
		$io->table(['Table', 'Owner', 'Op', 'Est. Count', 'Slow', 'Avg', 'Coverage'], $rows);

		/** @var list<array<string,mixed>> $recs */
		$recs = is_array($data['recommendations'] ?? null) ? $data['recommendations'] : [];
		if ([] !== $recs) {
			$io->section('Advisory Index Recommendations (not auto-applied)');
			foreach ($recs as $rec) {
				$io->writeln(sprintf('• [%s] %s', (string) $rec['table'], (string) $rec['ddl']));
				if (is_string($rec['note'] ?? null) && '' !== $rec['note']) {
					$io->writeln('  Note: '.$rec['note']);
				}
			}
		}

		return Command::SUCCESS;
	}
}

<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Site;

use iikiti\CMS\Site\SiteTableMigrationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:site:migrate-table-prefix',
	description: 'Provisions site_{id}_* tables without site_id columns for a given site (dry-run by default).',
)]
final class MigrateSiteTablesCommand extends Command
{
	public function __construct(
		private readonly SiteTableMigrationService $migrationService,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->addArgument('siteId', InputArgument::REQUIRED, 'Positive integer site ID')
			->addOption('execute', null, InputOption::VALUE_NONE, 'Actually create site_{id}_* tables (default is dry-run)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteId = (int) $input->getArgument('siteId');
		$dryRun = !(bool) $input->getOption('execute');

		try {
			$result = $this->migrationService->migrateSite($siteId, $dryRun);
		} catch (\InvalidArgumentException $e) {
			$io->error($e->getMessage());

			return Command::INVALID;
		}

		$io->title(sprintf('Site #%d Table Prefix Migration (%s)', $siteId, $dryRun ? 'DRY-RUN' : 'EXECUTED'));
		$io->listing($result['targetTables']);
		$io->table(
			['Legacy Table', 'Rows for Site'],
			array_map(static fn (string $k, int $v): array => [$k, (string) $v], array_keys($result['counts']), array_values($result['counts'])),
		);

		if ($dryRun) {
			$io->note('Re-run with --execute to create the site-prefixed tables.');
		} else {
			$io->success(sprintf('Provisioned %d site-prefixed tables for site #%d.', count($result['targetTables']), $siteId));
		}

		return Command::SUCCESS;
	}
}

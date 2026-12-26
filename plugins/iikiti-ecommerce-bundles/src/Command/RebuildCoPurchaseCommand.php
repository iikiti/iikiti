<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Command;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\EcommerceBundles\Service\CoPurchaseRollupBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:ecommerce:copurchase:rebuild',
	description: 'Rebuilds frequently-bought-together product pair rollups with a distinct-customer privacy floor.',
)]
final class RebuildCoPurchaseCommand extends Command
{
	public function __construct(
		private readonly CoPurchaseRollupBuilder $builder,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Optional site ID to rebuild.')->
			addOption('lookback-days', null, InputOption::VALUE_REQUIRED, 'Order lookback window in days (30-730).', (string) CoPurchaseRollupBuilder::DEFAULT_LOOKBACK_DAYS)->
			addOption('min-customers', null, InputOption::VALUE_REQUIRED, 'Minimum distinct customers per pair (>=3).', (string) CoPurchaseRollupBuilder::MIN_CUSTOMERS_FLOOR);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$lookbackDays = (int) $input->getOption('lookback-days');
		$minCustomers = max(CoPurchaseRollupBuilder::MIN_CUSTOMERS_FLOOR, (int) $input->getOption('min-customers'));
		$siteOpt = $input->getOption('site');

		if (is_numeric($siteOpt) && (int) $siteOpt > 0) {
			$siteIds = [(int) $siteOpt];
		} else {
			$lookup = $this->tableNames->resolve('object_lookup');
			$rows = $this->connection->fetchFirstColumn(sprintf("SELECT id FROM %s WHERE lower(type) = 'site' ORDER BY id ASC", $lookup));
			$siteIds = array_map(static fn (int|string $id): int => (int) $id, $rows);
		}

		foreach ($siteIds as $siteId) {
			$count = $this->builder->rebuildForSite($siteId, $lookbackDays, $minCustomers);
			$output->writeln(sprintf('Site #%d: rebuilt %d co-purchase pairs.', $siteId, $count));
		}

		return Command::SUCCESS;
	}
}

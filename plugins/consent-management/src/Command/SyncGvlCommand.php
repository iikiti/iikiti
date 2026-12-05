<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Command;

use iikiti\Extension\ConsentManagement\Service\IabGvlSyncService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:consent:sync-gvl',
	description: 'Fetch and cache the IAB Europe Global Vendor List (GVL v3) locally.',
)]
final class SyncGvlCommand extends Command
{
	public function __construct(private readonly IabGvlSyncService $gvlSync)
	{
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		try {
			$result = $this->gvlSync->sync();
			$output->writeln(sprintf(
				'<info>Synced IAB GVL v%d (%d vendors, updated %s).</info>',
				$result['vendorListVersion'],
				$result['vendorCount'],
				$result['lastUpdated'],
			));

			return Command::SUCCESS;
		} catch (\Throwable $e) {
			$output->writeln(sprintf('<error>GVL sync failed: %s</error>', $e->getMessage()));

			return Command::FAILURE;
		}
	}
}

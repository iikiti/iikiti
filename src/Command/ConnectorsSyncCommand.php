<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use iikiti\CMS\Connectors\Task\ConnectorPeriodicSyncTask;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:connectors:sync',
	description: 'Run scheduled inbound delta polling and reconciliation for enabled CRM/Accounting connectors.',
)]
final class ConnectorsSyncCommand extends Command
{
	public function __construct(
		private readonly ConnectorPeriodicSyncTask $syncTask,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this
			->addOption('plugin', null, InputOption::VALUE_OPTIONAL, 'Restrict to a specific connector plugin slug')
			->addOption('site', null, InputOption::VALUE_OPTIONAL, 'Restrict to a specific site ID');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$plugin = $input->getOption('plugin');
		$site = $input->getOption('site');
		$siteId = is_numeric($site) ? (int) $site : null;
		$pluginSlug = is_string($plugin) && '' !== trim($plugin) ? trim($plugin) : null;

		$synced = ($this->syncTask)($siteId, $pluginSlug);
		$output->writeln(sprintf('Synced %d connector binding(s).', $synced));

		return Command::SUCCESS;
	}
}

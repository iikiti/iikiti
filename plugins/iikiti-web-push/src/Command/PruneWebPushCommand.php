<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Command;

use iikiti\Extension\WebPush\Scheduler\WebPushMaintenanceHandler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:web-push:prune',
	description: 'Prune expired Web Push delivery logs and inactive subscriptions.',
)]
final class PruneWebPushCommand extends Command
{
	public function __construct(
		private readonly WebPushMaintenanceHandler $maintenanceHandler,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('days', null, InputOption::VALUE_OPTIONAL, 'Retention window in days', '90');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$days = max(7, (int) $input->getOption('days'));
		$deleted = $this->maintenanceHandler->pruneExpiredRecords($days);
		$io->success(sprintf('Pruned %d Web Push record(s) older than %d days.', $deleted, $days));

		return Command::SUCCESS;
	}
}

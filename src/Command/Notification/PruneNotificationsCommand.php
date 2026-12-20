<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Notification;

use iikiti\CMS\Notification\Digest\PruneNotificationsTask;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:notifications:prune',
	description: 'Prune read or archived notifications older than the retention window.',
)]
final class PruneNotificationsCommand extends Command
{
	public function __construct(
		private readonly PruneNotificationsTask $pruneTask,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('days', null, InputOption::VALUE_OPTIONAL, 'Retention window in days for read/archived notifications', '90');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$days = max(7, min(3650, (int) $input->getOption('days')));
		$deleted = $this->pruneTask->prune($days);

		$output->writeln(sprintf('Pruned %d old notification(s) (retention=%d days).', $deleted, $days));

		return Command::SUCCESS;
	}
}

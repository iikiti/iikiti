<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Notification;

use iikiti\CMS\Notification\Digest\NotificationDigestProcessor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:notifications:send-digests',
	description: 'Process and send due daily and weekly notification digest emails.',
)]
final class SendNotificationDigestsCommand extends Command
{
	public function __construct(
		private readonly NotificationDigestProcessor $processor,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('limit', null, InputOption::VALUE_OPTIONAL, 'Maximum due digest items to claim', '200');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$limit = max(1, min(1000, (int) $input->getOption('limit')));
		$stats = $this->processor->processDue($limit);

		$output->writeln(sprintf(
			'Processed notification digests: claimed=%d sent=%d groups=%d',
			$stats['claimed'],
			$stats['sent'],
			$stats['groups'],
		));

		return Command::SUCCESS;
	}
}

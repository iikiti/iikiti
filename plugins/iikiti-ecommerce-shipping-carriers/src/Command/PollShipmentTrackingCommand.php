<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Command;

use iikiti\Extension\EcommerceShippingCarriers\Scheduler\PollShipmentTrackingTask;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:ecommerce:shipping:poll-tracking',
	description: 'Poll active shipping carriers for tracking updates on non-terminal shipments.',
)]
final class PollShipmentTrackingCommand extends Command
{
	public function __construct(
		private readonly PollShipmentTrackingTask $task,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addOption('site', null, InputOption::VALUE_OPTIONAL, 'Restrict polling to a single site ID.');
		$this->addOption('limit', null, InputOption::VALUE_OPTIONAL, 'Maximum shipments to poll.', '100');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$rawSite = $input->getOption('site');
		$siteId = is_numeric($rawSite) ? (int) $rawSite : null;
		$rawLimit = $input->getOption('limit');
		$limit = is_numeric($rawLimit) ? (int) $rawLimit : 100;

		$count = ($this->task)($siteId, $limit);
		$output->writeln(sprintf('Polled tracking for %d shipment(s).', $count));

		return Command::SUCCESS;
	}
}

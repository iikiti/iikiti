<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Command;

use iikiti\Extension\Events\Service\CapacityHoldService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:events:release-expired-holds', description: 'Releases expired event ticket and resource slot capacity holds.')]
final class ReleaseExpiredHoldsCommand extends Command
{
	public function __construct(
		private readonly CapacityHoldService $holdService,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$count = $this->holdService->releaseExpired();
		$output->writeln(sprintf('Released %d expired hold(s).', $count));

		return Command::SUCCESS;
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Command;

use iikiti\Extension\Communications\Privacy\CommunicationsDataSubjectContributor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:communications:prune', description: 'Prune expired communications delivery logs and webhook events.')]
final class PruneCommunicationsCommand extends Command
{
	public function __construct(
		private readonly CommunicationsDataSubjectContributor $contributor,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('days', null, InputOption::VALUE_REQUIRED, 'Retention days', '90')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview without deleting');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$days = max(1, (int) $input->getOption('days'));
		$dryRun = (bool) $input->getOption('dry-run');
		$cutoff = new \DateTimeImmutable(sprintf('-%d days', $days), new \DateTimeZone('UTC'));

		$result = $this->contributor->pruneExpiredData('communications_delivery_logs', $cutoff, null, $dryRun);
		$expiredCopies = $this->contributor->pruneExpiredMessageCopies(null, $dryRun);
		$output->writeln(sprintf(
			'%s: %d delivery logs older than %d days; %d expired message copies cleared.',
			$dryRun ? 'Dry-run' : 'Pruned',
			$result->deletedCount,
			$days,
			$expiredCopies,
		));

		return Command::SUCCESS;
	}
}

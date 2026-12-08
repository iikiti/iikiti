<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use iikiti\CMS\Content\Release\ScheduledReleaseProcessor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:content:releases:process-scheduled', description: 'Process due scheduled Coordinated Content Releases.')]
final class ContentReleaseProcessScheduledCommand extends Command
{
	public function __construct(
		private readonly ScheduledReleaseProcessor $processor,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addOption('limit', null, InputOption::VALUE_OPTIONAL, 'Maximum releases to process', 20)->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Count due releases without publishing')->
			addOption('json', null, InputOption::VALUE_NONE, 'Output JSON');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$limit = (int) $input->getOption('limit');
		$dryRun = (bool) $input->getOption('dry-run');
		$result = $this->processor->processDue(limit: $limit, dryRun: $dryRun);

		if ((bool) $input->getOption('json')) {
			$output->writeln((string) json_encode($result, \JSON_PRETTY_PRINT));

			return $result['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
		}

		$io = new SymfonyStyle($input, $output);
		$io->success(sprintf('Processed scheduled releases: published=%d, failed=%d', $result['published'], $result['failed']));

		return $result['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
	}
}

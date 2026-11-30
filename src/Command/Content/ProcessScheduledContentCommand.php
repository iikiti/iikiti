<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use iikiti\CMS\Content\Publishing\ScheduledContentProcessor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:content:publishing:process-scheduled',
	description: 'Process due scheduled content publish and unpublish jobs.',
)]
final class ProcessScheduledContentCommand extends Command
{
	public function __construct(
		private readonly ScheduledContentProcessor $processor,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum items per pass (1-500)', '50')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report due counts without mutating state')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output raw JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$limit = max(1, min(500, (int) $input->getOption('limit')));
		$dryRun = (bool) $input->getOption('dry-run');
		$result = $this->processor->processDue(null, $limit, $dryRun);

		if (true === $input->getOption('json')) {
			$output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		$io = new SymfonyStyle($input, $output);
		$io->success(sprintf(
			'%sPublished: %d, Unpublished: %d, Failed: %d',
			$dryRun ? '[DRY RUN] ' : '',
			$result['published'],
			$result['unpublished'],
			$result['failed'],
		));

		return Command::SUCCESS;
	}
}

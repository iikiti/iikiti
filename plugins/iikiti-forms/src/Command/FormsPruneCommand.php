<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Command;

use iikiti\Extension\Forms\Service\FormSubmissionRetentionService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:forms:prune', description: 'Prune expired spam/submissions and anonymize aged form PII according to retention policies.')]
final class FormsPruneCommand extends Command
{
	public function __construct(
		private readonly FormSubmissionRetentionService $retentionService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_OPTIONAL, 'Filter by site ID')->
			addOption('form', null, InputOption::VALUE_OPTIONAL, 'Filter by form slug')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview counts without modifying records');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$site = $input->getOption('site');
		$form = $input->getOption('form');
		$dryRun = (bool) $input->getOption('dry-run');

		$stats = $this->retentionService->run(
			is_numeric($site) ? (int) $site : null,
			is_string($form) ? $form : null,
			$dryRun,
		);

		$output->writeln(sprintf(
			'%sSpam deleted: %d | Expired deleted: %d | Anonymized: %d',
			$dryRun ? '[DRY RUN] ' : '',
			$stats['spamDeleted'],
			$stats['expiredDeleted'],
			$stats['anonymized'],
		));

		return Command::SUCCESS;
	}
}

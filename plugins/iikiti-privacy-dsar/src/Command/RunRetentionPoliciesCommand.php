<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Command;

use iikiti\Extension\PrivacyDsar\Service\RetentionPolicyRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:privacy:retention:run',
	description: 'Evaluate enabled privacy retention policies and prune/anonymize expired personal data.',
)]
final class RunRetentionPoliciesCommand extends Command
{
	public function __construct(
		private readonly RetentionPolicyRunner $runner,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Optional site ID (0 = global)')->
			addOption('contributor', null, InputOption::VALUE_REQUIRED, 'Optional contributor key filter')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview counts without deleting or anonymizing data');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteOpt = $input->getOption('site');
		$siteId = null !== $siteOpt && is_numeric($siteOpt) ? (int) $siteOpt : null;
		$contributor = $input->getOption('contributor');
		$dryRun = (bool) $input->getOption('dry-run');

		$run = $this->runner->run(
			siteId: $siteId,
			contributorFilter: \is_string($contributor) ? $contributor : null,
			dryRun: $dryRun,
			triggerType: 'cli',
		);

		$data = $run->toArray();
		$io->success(sprintf(
			'Retention %s complete: %d policies evaluated, %d deleted, %d anonymized.',
			$dryRun ? 'dry-run' : 'run',
			(int) $data['policiesEvaluated'],
			(int) $data['totalDeleted'],
			(int) $data['totalAnonymized'],
		));

		return Command::SUCCESS;
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Command;

use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Service\ContentStalenessEvaluator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:content-health:check-staleness', description: 'Evaluate content staleness policies and create Workflow Task Inbox review items.')]
final class CheckStalenessCommand extends Command
{
	public function __construct(
		private readonly SiteRepository $sites,
		private readonly ContentStalenessEvaluator $evaluator,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addOption('site', null, InputOption::VALUE_OPTIONAL, 'Site ID to evaluate (default: all active sites)')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Evaluate without creating workflow tasks');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteOpt = $input->getOption('site');
		$dryRun = (bool) $input->getOption('dry-run');

		$targets = is_numeric($siteOpt) ?
			array_filter([$this->sites->find((int) $siteOpt, null, null, ['filterBySite' => false, 'filterByPublished' => false])]) :
			$this->sites->findAll();

		foreach ($targets as $site) {
			if (null === $site->getId()) {
				continue;
			}
			$res = $this->evaluator->evaluateSite((int) $site->getId(), $dryRun);
			$output->writeln(sprintf(
				'Site #%d: evaluated=%d, overdue=%d, tasksCreated=%d%s',
				(int) $site->getId(),
				$res['evaluated'],
				$res['overdue'],
				$res['tasksCreated'],
				$dryRun ? ' (dry-run)' : '',
			));
		}

		return Command::SUCCESS;
	}
}

<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use iikiti\CMS\ConnectedAccounts\Analytics\ConnectedAccountAnalyticsSyncService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:connected-accounts:check-sync',
	description: 'Check linked Google Analytics and Google Tag Manager accounts for missing events, dimensions, metrics, or tags.',
)]
final class ConnectedAccountsCheckSyncCommand extends Command
{
	public function __construct(
		private readonly ConnectedAccountAnalyticsSyncService $syncService,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('site', null, InputOption::VALUE_REQUIRED, 'Restrict check to a specific site ID.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteOption = $input->getOption('site');
		$siteId = null !== $siteOption && is_numeric($siteOption) ? (int) $siteOption : null;

		$summary = $this->syncService->checkAllSiteLinks($siteId);
		$output->writeln(sprintf(
			'Checked %d GA4/GTM site link(s): %d drift detected, %d error(s).',
			$summary['checked'],
			$summary['driftDetected'],
			$summary['errors'],
		));

		return $summary['errors'] > 0 ? Command::FAILURE : Command::SUCCESS;
	}
}

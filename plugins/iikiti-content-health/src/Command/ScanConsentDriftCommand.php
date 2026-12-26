<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Command;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftScan;
use iikiti\Extension\ContentHealth\Service\ConsentDrift\ConsentDriftScannerService;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:content-health:scan-consent-drift',
	description: 'Runs the hybrid Consent & Third-Party Script Drift Scanner for one or all sites.',
)]
final class ScanConsentDriftCommand extends Command
{
	public function __construct(
		private readonly SiteRepository $sites,
		private readonly PluginActivationChecker $activationChecker,
		private readonly ConsentDriftScannerService $scanner,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Limit scan to a single site ID')->
			addOption('headless', null, InputOption::VALUE_NONE, 'Enable optional headless Playwright probe if installed')->
			addOption('json', null, InputOption::VALUE_NONE, 'Output results as JSON');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteOption = $input->getOption('site');
		$forceHeadless = (bool) $input->getOption('headless');
		$asJson = (bool) $input->getOption('json');

		if (is_string($siteOption) && '' !== $siteOption) {
			$site = $this->sites->find((int) $siteOption);
			$targets = null !== $site ? [$site] : [];
		} else {
			$targets = $this->sites->findAll();
		}

		if ([] === $targets) {
			$output->writeln('<comment>No matching sites found.</comment>');

			return Command::FAILURE;
		}

		$results = [];
		foreach ($targets as $site) {
			if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
				continue;
			}
			$scan = $this->scanner->runForSite(
				$site,
				ContentHealthConsentDriftScan::TRIGGER_CLI,
				$forceHeadless,
			);
			$results[] = $scan->toArray();
		}

		if ($asJson) {
			$output->writeln((string) json_encode($results, \JSON_PRETTY_PRINT));

			return Command::SUCCESS;
		}

		foreach ($results as $r) {
			$output->writeln(sprintf(
				'Site #%d [%s]: %d pages scanned, %d CSP hits correlated, headless=%s, %d opened, %d resolved.',
				(int) $r['siteId'],
				(string) $r['status'],
				(int) $r['pagesScanned'],
				(int) $r['cspReportsCorrelated'],
				((bool) $r['headlessUsed']) ? 'yes' : 'no',
				(int) $r['findingsOpened'],
				(int) $r['findingsResolved'],
			));
		}

		return Command::SUCCESS;
	}
}

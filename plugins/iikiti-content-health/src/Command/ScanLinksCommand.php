<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Command;

use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Service\LinkScannerService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:content-health:scan-links', description: 'Run a broken-link scan for one or all active sites.')]
final class ScanLinksCommand extends Command
{
	public function __construct(
		private readonly SiteRepository $sites,
		private readonly LinkScannerService $scanner,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addOption('site', null, InputOption::VALUE_OPTIONAL, 'Site ID to scan (default: all active sites)')->
			addOption('scope', null, InputOption::VALUE_OPTIONAL, 'Link scope: all, internal, external', 'all');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteOpt = $input->getOption('site');
		$scope = is_string($input->getOption('scope')) ? $input->getOption('scope') : 'all';

		$targets = is_numeric($siteOpt) ?
			array_filter([$this->sites->find((int) $siteOpt, null, null, ['filterBySite' => false, 'filterByPublished' => false])]) :
			$this->sites->findAll();

		foreach ($targets as $site) {
			if (null === $site->getId()) {
				continue;
			}
			$scan = $this->scanner->scanSite((int) $site->getId(), 'cli', $scope);
			if (null !== $scan) {
				$output->writeln(sprintf(
					'Site #%d: status=%s, sources=%d, checked=%d, broken=%d',
					(int) $site->getId(),
					$scan->getStatus(),
					$scan->getSourcesScanned(),
					$scan->getLinksChecked(),
					$scan->getBrokenCount(),
				));
			}
		}

		return Command::SUCCESS;
	}
}

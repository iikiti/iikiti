<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceTax\Entity\TaxSourceConfig;
use iikiti\Extension\EcommerceTax\Service\TaxRateSyncService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:ecommerce:tax:sync', description: 'Download and atomically sync tax rates from enabled sources.')]
final class SyncTaxRatesCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly TaxRateSyncService $syncService,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('site-id', null, InputOption::VALUE_REQUIRED, 'Filter by site ID');
		$this->addOption('source', null, InputOption::VALUE_REQUIRED, 'Filter by source code');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$criteria = ['enabled' => true];
		$siteId = $input->getOption('site-id');
		if (is_numeric($siteId)) {
			$criteria['siteId'] = (int) $siteId;
		}
		$source = $input->getOption('source');
		if (is_string($source) && '' !== trim($source)) {
			$criteria['sourceCode'] = trim($source);
		}

		/** @var list<TaxSourceConfig> $configs */
		$configs = $this->entityManager->getRepository(TaxSourceConfig::class)->findBy($criteria);
		foreach ($configs as $config) {
			$count = $this->syncService->syncSource($config, null, 'system');
			$output->writeln(sprintf('Synced %d rates for site=%d source=%s', $count, $config->getSiteId(), $config->getSourceCode()));
		}

		return Command::SUCCESS;
	}
}

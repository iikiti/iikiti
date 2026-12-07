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

#[AsCommand(name: 'iikiti:ecommerce:tax:check-updates', description: 'Check configured tax rate sources for updates.')]
final class CheckTaxUpdatesCommand extends Command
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
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$criteria = ['enabled' => true];
		$siteId = $input->getOption('site-id');
		if (is_numeric($siteId)) {
			$criteria['siteId'] = (int) $siteId;
		}

		/** @var list<TaxSourceConfig> $configs */
		$configs = $this->entityManager->getRepository(TaxSourceConfig::class)->findBy($criteria);
		foreach ($configs as $config) {
			$result = $this->syncService->checkForUpdates($config);
			$output->writeln(sprintf(
				'site=%d source=%s hasUpdate=%s message=%s',
				$config->getSiteId(),
				$config->getSourceCode(),
				$result->hasUpdate ? 'yes' : 'no',
				$result->message ?? '',
			));
		}

		return Command::SUCCESS;
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Translation\Service\TranslationDriftService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:translation:scan-drift', description: 'Scan site content and refresh translation coverage and drift states.')]
final class ScanDriftCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly PluginActivationChecker $activationChecker,
		private readonly TranslationDriftService $driftService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID to scan.')->
			addOption('json', null, InputOption::VALUE_NONE, 'Output JSON summary.');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteId = (int) ($input->getOption('site') ?? 0);
		if ($siteId <= 0) {
			$output->writeln('<error>--site=<id> is required.</error>');

			return Command::FAILURE;
		}
		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site) {
			$output->writeln(sprintf('<error>Site #%d not found.</error>', $siteId));

			return Command::FAILURE;
		}
		if (!$this->activationChecker->isActiveForSite('iikiti-translation', $site)) {
			$output->writeln(sprintf('<error>iikiti-translation is not active for site #%d.</error>', $siteId));

			return Command::FAILURE;
		}

		$result = $this->driftService->scanSite($site);
		if (true === $input->getOption('json')) {
			$output->writeln(json_encode($result, JSON_THROW_ON_ERROR));
		} else {
			$output->writeln(sprintf('Scanned %d objects, updated %d locale states.', $result['scannedObjects'], $result['updatedStates']));
		}

		return Command::SUCCESS;
	}
}

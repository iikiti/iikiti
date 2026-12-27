<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Translation\Service\TranslationDriftService;
use iikiti\Extension\Translation\Service\TranslationExchangeService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:translation:export', description: 'Export translatable content to XLIFF 2.1 or JSON.')]
final class ExportCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly PluginActivationChecker $activationChecker,
		private readonly TranslationDriftService $driftService,
		private readonly TranslationExchangeService $exchange,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID.')->
			addOption('target-locale', null, InputOption::VALUE_REQUIRED, 'Target BCP 47 locale.')->
			addOption('source-locale', null, InputOption::VALUE_OPTIONAL, 'Source BCP 47 locale.')->
			addOption('format', null, InputOption::VALUE_OPTIONAL, 'Export format: xliff21 or json.', 'xliff21')->
			addOption('drifted-only', null, InputOption::VALUE_NONE, 'Export only drifted items.');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteId = (int) ($input->getOption('site') ?? 0);
		$targetLocale = trim((string) ($input->getOption('target-locale') ?? ''));
		if ($siteId <= 0 || '' === $targetLocale) {
			$output->writeln('<error>--site and --target-locale are required.</error>');

			return Command::FAILURE;
		}
		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite('iikiti-translation', $site)) {
			$output->writeln('<error>Site not found or iikiti-translation is inactive.</error>');

			return Command::FAILURE;
		}

		$sourceLocale = trim((string) ($input->getOption('source-locale') ?? ($site->getDefaultLocale()?->getTag() ?? 'en')));
		$status = true === $input->getOption('drifted-only') ? TranslationDriftService::STATUS_DRIFTED : null;
		$summary = $this->driftService->getCoverageSummary($site, $targetLocale, $status, limit: 200);
		$objects = array_map(static fn (array $r): array => ['objectType' => (string) $r['objectType'], 'objectId' => (int) $r['objectId']], $summary['items']);

		$format = (string) ($input->getOption('format') ?? 'xliff21');
		$exported = $this->exchange->export($site, $sourceLocale, $targetLocale, $objects, $format);
		$output->writeln($exported['content']);

		return Command::SUCCESS;
	}
}

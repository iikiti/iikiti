<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Web\StaticExport\StaticSiteExporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:export:static',
	description: 'Exports a site\'s publicly live content and assets to a static HTML bundle.',
)]
final class StaticExportCommand extends Command
{
	public function __construct(
		private readonly SiteRepository $sites,
		private readonly StaticSiteExporter $exporter,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('siteId', InputArgument::REQUIRED, 'Numeric site ID to export')->
			addOption('output', null, InputOption::VALUE_REQUIRED, 'Output directory override')->
			addOption('locale', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Locale(s) to export')->
			addOption('archive', null, InputOption::VALUE_NONE, 'Create a .tar.gz archive')->
			addOption('no-assets', null, InputOption::VALUE_NONE, 'Skip copying /build static assets')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Plan export without writing files')->
			addOption('json', null, InputOption::VALUE_NONE, 'Output result as JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteId = (int) $input->getArgument('siteId');
		$site = $this->sites->find($siteId);
		if (!$site instanceof Site) {
			$output->writeln(sprintf('<error>Site %d not found.</error>', $siteId));

			return Command::FAILURE;
		}

		$locales = array_values(array_filter((array) $input->getOption('locale'), 'is_string'));
		$outputDir = $input->getOption('output');

		try {
			$result = $this->exporter->export(
				site: $site,
				buildId: 0,
				outputDirOverride: is_string($outputDir) ? $outputDir : null,
				locales: $locales,
				includeAssets: !((bool) $input->getOption('no-assets')),
				createArchive: (bool) $input->getOption('archive'),
				dryRun: (bool) $input->getOption('dry-run'),
				allowAbsoluteOutputDir: true,
			);
		} catch (\Throwable $exception) {
			$output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

			return Command::FAILURE;
		}

		if ((bool) $input->getOption('json')) {
			$output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

			return Command::SUCCESS;
		}

		$output->writeln(sprintf(
			'Exported %d page(s) and %d asset(s) to %s (manifest SHA-256: %s)',
			$result['pageCount'],
			$result['assetCount'],
			$result['archivePath'] ?? $result['outputDir'],
			$result['manifestSha256'],
		));

		return Command::SUCCESS;
	}
}

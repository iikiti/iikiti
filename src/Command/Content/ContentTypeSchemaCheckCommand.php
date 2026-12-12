<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use iikiti\CMS\Content\SchemaEvolution\SchemaDriftChecker;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:content-type:schema:check', description: 'Check live entries and references for schema drift without mutating.')]
final class ContentTypeSchemaCheckCommand extends Command
{
	public function __construct(
		private readonly ContentTypeDefinitionRepository $contentTypes,
		private readonly SchemaDriftChecker $driftChecker,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('slug', InputArgument::OPTIONAL, 'Content type slug (omit to check all)')->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID (0 for global; omit to check all sites when slug is omitted)')->
			addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (table|json)', 'table')->
			addOption('fail-on-drift', null, InputOption::VALUE_NONE, 'Exit with non-zero code if drift is detected');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$slug = $input->getArgument('slug');
		$siteOpt = $input->getOption('site');
		$siteFilter = null !== $siteOpt ? (int) $siteOpt : null;

		$targets = [];
		if (is_string($slug) && '' !== trim($slug)) {
			$siteId = $siteFilter ?? 0;
			$ct = $this->contentTypes->findOneBy(['site' => $siteId, 'slug' => trim($slug)], null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$ct instanceof ContentTypeDefinition) {
				$io->error(sprintf('Content type "%s" not found for site %d.', $slug, $siteId));

				return Command::FAILURE;
			}
			$targets[] = $ct;
		} else {
			$all = $this->contentTypes->findAllWithProperties();
			$targets = null === $siteFilter ?
				$all :
				array_values(array_filter($all, static fn (ContentTypeDefinition $c): bool => (int) $c->getSiteId() === $siteFilter));
		}

		$reports = [];
		$anyDrift = false;
		foreach ($targets as $ct) {
			$report = $this->driftChecker->check($ct);
			$reports[] = $report;
			if (true === ($report['hasDrift'] ?? false)) {
				$anyDrift = true;
			}
		}

		if ('json' === strtolower((string) $input->getOption('format'))) {
			$output->writeln(json_encode($reports, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
		} else {
			$rows = array_map(static fn (array $r): array => [
				$r['slug'],
				'v'.$r['schemaVersion'],
				$r['totalEntries'],
				count((array) $r['orphanProperties']),
				count((array) $r['invalidValues']),
				count((array) $r['brokenReferences']),
				true === ($r['hasDrift'] ?? false) ? 'DRIFT' : 'OK',
			], $reports);
			$io->table(['Slug', 'Version', 'Entries', 'Orphans', 'Invalid Fields', 'Broken Refs', 'Status'], $rows);
		}

		return ($anyDrift && (bool) $input->getOption('fail-on-drift')) ? Command::FAILURE : Command::SUCCESS;
	}
}

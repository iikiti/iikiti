<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use iikiti\CMS\Content\SchemaEvolution\ContentTypeSchemaEvolutionService;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:content-type:schema:dry-run', description: 'Run a dry-run schema impact analysis for a custom content type.')]
final class ContentTypeSchemaDryRunCommand extends Command
{
	public function __construct(
		private readonly ContentTypeDefinitionRepository $contentTypes,
		private readonly ContentTypeSchemaEvolutionService $schemaEvolution,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('slug', InputArgument::REQUIRED, 'Content type slug')->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID (0 for global)', '0')->
			addOption('schema', null, InputOption::VALUE_REQUIRED, 'Path to proposed field schema JSON file')->
			addOption('operations', null, InputOption::VALUE_REQUIRED, 'Path to optional migration operations JSON file')->
			addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (table|json)', 'table');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$slug = (string) $input->getArgument('slug');
		$siteId = (int) $input->getOption('site');
		$schemaFile = (string) ($input->getOption('schema') ?? '');
		if ('' === $schemaFile || !is_file($schemaFile)) {
			$io->error('A valid --schema JSON file path is required.');

			return Command::FAILURE;
		}

		$ct = $this->contentTypes->findOneBy(['site' => $siteId, 'slug' => $slug], null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$ct instanceof ContentTypeDefinition) {
			$io->error(sprintf('Content type "%s" not found for site %d.', $slug, $siteId));

			return Command::FAILURE;
		}

		$fields = json_decode((string) file_get_contents($schemaFile), true);
		if (!is_array($fields)) {
			$io->error('Invalid JSON in --schema file.');

			return Command::FAILURE;
		}

		$ops = [];
		$opsFile = $input->getOption('operations');
		if (is_string($opsFile) && '' !== $opsFile) {
			if (!is_file($opsFile)) {
				$io->error('Invalid --operations file path.');

				return Command::FAILURE;
			}
			$decodedOps = json_decode((string) file_get_contents($opsFile), true);
			if (!is_array($decodedOps)) {
				$io->error('Invalid JSON in --operations file.');

				return Command::FAILURE;
			}
			$ops = $decodedOps;
		}

		$report = $this->schemaEvolution->dryRun($ct, $fields, $ops, 0);
		if ('json' === strtolower((string) $input->getOption('format'))) {
			$output->writeln(json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		$io->title(sprintf('Schema Impact Report: %s (v%d → v%d)', $report->slug, $report->currentVersion, $report->nextVersion));
		$io->text(sprintf('Total entries: %d | Requires confirmation: %s | Impact token: %s', $report->totalEntries, $report->requiresConfirmation ? 'YES' : 'no', (string) $report->impactToken));
		$rows = [];
		foreach ($report->changes as $c) {
			$rows[] = [$c->field, $c->kind, $c->severity, $c->summary];
		}
		if ([] !== $rows) {
			$io->table(['Field', 'Kind', 'Severity', 'Summary'], $rows);
		}

		return Command::SUCCESS;
	}
}

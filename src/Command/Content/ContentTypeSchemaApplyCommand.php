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

#[AsCommand(name: 'iikiti:content-type:schema:apply', description: 'Apply a schema migration for a custom content type.')]
final class ContentTypeSchemaApplyCommand extends Command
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
			addOption('impact-token', null, InputOption::VALUE_REQUIRED, 'Impact confirmation token from dry-run')->
			addOption('yes', 'y', InputOption::VALUE_NONE, 'Run dry-run and prompt interactively for confirmation');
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

		$token = is_string($input->getOption('impact-token')) ? $input->getOption('impact-token') : null;
		if (null === $token && (bool) $input->getOption('yes')) {
			if (!$input->isInteractive()) {
				$io->error('Non-interactive mode requires an explicit --impact-token.');

				return Command::FAILURE;
			}
			$report = $this->schemaEvolution->dryRun($ct, $fields, $ops, 0);
			$io->text(sprintf('Affected entries: %d | Changes: %d', $report->totalEntries, count($report->changes)));
			if (!$io->confirm('Proceed with applying this schema change?', false)) {
				$io->warning('Aborted.');

				return Command::FAILURE;
			}
			$token = $report->impactToken;
		}

		$result = $this->schemaEvolution->apply(
			ct: $ct,
			rawFields: $fields,
			rawOperations: $ops,
			expectedSchemaVersion: $ct->getSchemaVersion(),
			impactToken: $token,
			actorId: 0,
			actorType: 'system',
		);

		if ('confirmation_required' === $result['mode']) {
			$io->error('Impact confirmation required. Run dry-run and pass --impact-token.');

			return Command::FAILURE;
		}

		$io->success(sprintf('Schema migration finished (%s).', $result['mode']));

		return Command::SUCCESS;
	}
}

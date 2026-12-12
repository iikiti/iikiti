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

#[AsCommand(name: 'iikiti:content-type:schema:migrations', description: 'List schema migration runs for a custom content type.')]
final class ContentTypeSchemaMigrationsCommand extends Command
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
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID (0 for global)', '0');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$slug = (string) $input->getArgument('slug');
		$siteId = (int) $input->getOption('site');

		$ct = $this->contentTypes->findOneBy(['site' => $siteId, 'slug' => $slug], null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$ct instanceof ContentTypeDefinition) {
			$io->error(sprintf('Content type "%s" not found for site %d.', $slug, $siteId));

			return Command::FAILURE;
		}

		$runs = $this->schemaEvolution->listRuns((int) $ct->getId());
		if ([] === $runs) {
			$io->info('No schema migration runs recorded.');

			return Command::SUCCESS;
		}

		$rows = array_map(static fn (array $r): array => [
			$r['id'],
			sprintf('v%d → v%d', $r['fromVersion'], $r['toVersion']),
			$r['status'],
			$r['affectedEntries'],
			$r['affectedValues'],
			$r['createdAt'],
		], $runs);

		$io->table(['Run ID', 'Version', 'Status', 'Entries', 'Values', 'Created'], $rows);

		return Command::SUCCESS;
	}
}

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

#[AsCommand(name: 'iikiti:content-type:schema:repair', description: 'Retry post-commit followups for a completed_with_followups schema migration run.')]
final class ContentTypeSchemaRepairCommand extends Command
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
			addArgument('runId', InputArgument::REQUIRED, 'Migration run ID to repair')->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID (0 for global)', '0');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$slug = (string) $input->getArgument('slug');
		$runId = (int) $input->getArgument('runId');
		$siteId = (int) $input->getOption('site');

		$ct = $this->contentTypes->findOneBy(['site' => $siteId, 'slug' => $slug], null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$ct instanceof ContentTypeDefinition) {
			$io->error(sprintf('Content type "%s" not found for site %d.', $slug, $siteId));

			return Command::FAILURE;
		}

		$res = $this->schemaEvolution->repair($ct, $runId);
		if (true === ($res['allOk'] ?? false)) {
			$io->success(sprintf('Repaired followups for run #%d.', $runId));

			return Command::SUCCESS;
		}

		$io->warning(sprintf('Some followups still failed for run #%d.', $runId));

		return Command::FAILURE;
	}
}

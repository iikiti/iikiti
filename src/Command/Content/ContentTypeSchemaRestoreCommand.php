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

#[AsCommand(name: 'iikiti:content-type:schema:restore', description: 'Restore a custom content type schema and backed-up values from a completed migration run.')]
final class ContentTypeSchemaRestoreCommand extends Command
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
			addArgument('runId', InputArgument::REQUIRED, 'Migration run ID to restore')->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID (0 for global)', '0')->
			addOption('impact-token', null, InputOption::VALUE_REQUIRED, 'Restore confirmation token')->
			addOption('yes', 'y', InputOption::VALUE_NONE, 'Confirm restore after reviewing modified-since-run count');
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

		$token = is_string($input->getOption('impact-token')) ? $input->getOption('impact-token') : null;
		$skip = (bool) $input->getOption('yes');
		$res = $this->schemaEvolution->restore($ct, $runId, 0, 'system', $token, $skip);
		if ('confirmation_required' === ($res['mode'] ?? null)) {
			$io->warning(sprintf(
				'Restore requires confirmation: %d entry/entries were modified since run #%d. Re-run with --yes or --impact-token=%s',
				(int) ($res['modifiedSinceRun'] ?? 0),
				$runId,
				(string) ($res['impactToken'] ?? ''),
			));

			return Command::FAILURE;
		}

		$io->success(sprintf('Restored "%s" from run #%d (new schemaVersion: v%d, modified since run: %d).', $slug, $runId, (int) $res['schemaVersion'], (int) ($res['modifiedSinceRun'] ?? 0)));

		return Command::SUCCESS;
	}
}

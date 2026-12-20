<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Reference\EntityReferenceIndexer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:references:rebuild',
	description: 'Rebuilds the unified entity_references inverted dependency index across core and active plugins.',
)]
final class RebuildEntityReferencesCommand extends Command
{
	public function __construct(
		private readonly EntityReferenceIndexer $indexer,
		private readonly AuditRecorder $auditRecorder,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('site-id', null, InputOption::VALUE_REQUIRED, 'Optional site ID to rebuild.')->
			addOption('type', null, InputOption::VALUE_REQUIRED, 'Optional canonical source type to rebuild.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);

		$siteIdOpt = $input->getOption('site-id');
		$siteId = null;
		if (null !== $siteIdOpt && '' !== $siteIdOpt) {
			if (!ctype_digit((string) $siteIdOpt)) {
				$io->error('--site-id must be a non-negative integer.');

				return Command::INVALID;
			}
			$siteId = (int) $siteIdOpt;
		}

		$sourceTypeOpt = $input->getOption('type');
		$sourceType = is_string($sourceTypeOpt) && '' !== trim($sourceTypeOpt) ? trim($sourceTypeOpt) : null;

		$result = $this->indexer->rebuildAll($siteId, $sourceType);

		$this->auditRecorder->record(
			action: 'references_rebuilt',
			summary: sprintf(
				'Rebuilt entity_references index (%d sources across %d contributors).',
				$result['sourcesProcessed'],
				$result['contributors'],
			),
			objectType: 'entity_references',
			objectId: null,
			siteId: $siteId ?? 0,
			actorType: 'system',
			details: [
				'sourcesProcessed' => $result['sourcesProcessed'],
				'contributors' => $result['contributors'],
				'sourceType' => $sourceType,
			],
		);

		$io->success(sprintf(
			'Rebuilt entity_references: %d source(s) processed across %d contributor(s).',
			$result['sourcesProcessed'],
			$result['contributors'],
		));

		return Command::SUCCESS;
	}
}

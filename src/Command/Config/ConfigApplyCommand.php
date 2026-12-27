<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Config;

use iikiti\CMS\Transfer\ChangeSet\ChangeSetApplier;
use iikiti\CMS\Transfer\ChangeSet\ChangeSetPlanner;
use iikiti\CMS\Transfer\ChangeSet\ConfigSyncStateStore;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\ConfigCodecRegistry;
use iikiti\CMS\Transfer\Config\ConfigManifestRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:config:apply',
	description: 'Apply GitOps YAML manifests to the database (exit 0 ok, 1 refused, 2 error).',
)]
final class ConfigApplyCommand extends Command
{
	public function __construct(
		private readonly ConfigManifestRepository $repository,
		private readonly ConfigCodecRegistry $codecs,
		private readonly ConfigSyncStateStore $stateStore,
		private readonly ChangeSetPlanner $planner,
		private readonly ChangeSetApplier $applier,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('dir', null, InputOption::VALUE_REQUIRED, 'Manifest directory.', ConfigManifestRepository::DEFAULT_DIR)->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Plan without writing changes.')->
			addOption('allow-delete', null, InputOption::VALUE_NONE, 'Allow deleting managed items absent from manifests.')->
			addOption('allow-breaking', null, InputOption::VALUE_NONE, 'Allow breaking content-type schema changes.')->
			addOption('on-conflict', null, InputOption::VALUE_REQUIRED, 'Conflict policy: abort|source|target.', 'abort');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$dir = (string) $input->getOption('dir');
		$dryRun = (bool) $input->getOption('dry-run');
		$allowDelete = (bool) $input->getOption('allow-delete');
		$allowBreaking = (bool) $input->getOption('allow-breaking');
		$onConflict = strtolower((string) $input->getOption('on-conflict'));

		if (!in_array($onConflict, ['abort', 'source', 'target'], true)) {
			$io->error('Invalid --on-conflict value. Expected abort, source, or target.');

			return 2;
		}

		try {
			$loaded = $this->repository->load($dir);
			$managed = $loaded['config']['managedTypes'] ?? [];
			$types = is_array($managed) && [] !== $managed ?
				array_values(array_filter(array_keys($managed), 'is_string')) :
				$this->codecs->types(gitOpsOnly: true);

			$current = $this->repository->loadCurrentItems($types);
			$baseState = $this->stateStore->loadForSource('git');
			$changeSet = $this->planner->plan('git', $loaded['items'], $current, $baseState);

			$context = new ApplyContext(
				dryRun: $dryRun,
				allowDelete: $allowDelete,
				allowBreaking: $allowBreaking,
				actorId: 'system',
				sourceLabel: 'git',
				siteIdByUuid: $this->repository->siteIdByUuid(),
			);

			$summary = $this->applier->apply($changeSet, $context, $onConflict);
		} catch (\RuntimeException $e) {
			$io->error($e->getMessage());

			return 1;
		} catch (\Throwable $e) {
			$io->error('Config apply failed: '.$e->getMessage());

			return 2;
		}

		$io->success(sprintf(
			'%s: %d applied, %d deleted, %d skipped, %d conflict(s).',
			$dryRun ? 'Dry-run' : 'Applied',
			$summary['applied'],
			$summary['deleted'],
			$summary['skipped'],
			$summary['conflicts'],
		));

		return 0;
	}
}

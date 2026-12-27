<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Config;

use iikiti\CMS\Transfer\ChangeSet\ChangeSetPlanner;
use iikiti\CMS\Transfer\ChangeSet\ConfigSyncStateStore;
use iikiti\CMS\Transfer\Config\ConfigCodecRegistry;
use iikiti\CMS\Transfer\Config\ConfigManifestRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * CI drift guard checking for unmanaged production changes against GitOps
 * manifests and `config_sync_state`. Exits `0` clean, `3` drift, `2` error.
 */
#[AsCommand(
	name: 'iikiti:config:drift-check',
	description: 'Detect unmanaged drift against GitOps manifests (exit 0 clean, 3 drift, 2 error).',
)]
final class ConfigDriftCheckCommand extends Command
{
	public function __construct(
		private readonly ConfigManifestRepository $repository,
		private readonly ConfigCodecRegistry $codecs,
		private readonly ConfigSyncStateStore $stateStore,
		private readonly ChangeSetPlanner $planner,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('dir', null, InputOption::VALUE_REQUIRED, 'Manifest directory.', ConfigManifestRepository::DEFAULT_DIR)->
			addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: table|json|github.', 'table');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$dir = (string) $input->getOption('dir');
		$format = strtolower((string) $input->getOption('format'));

		try {
			$loaded = $this->repository->load($dir);
			$managed = $loaded['config']['managedTypes'] ?? [];
			$types = is_array($managed) && [] !== $managed ?
				array_values(array_filter(array_keys($managed), 'is_string')) :
				$this->codecs->types(gitOpsOnly: true);

			$current = $this->repository->loadCurrentItems($types);
			$baseState = $this->stateStore->loadForSource('git');
			$changeSet = $this->planner->plan('git', $loaded['items'], $current, $baseState, detectDrift: true, proposeDeletes: false);
		} catch (\Throwable $e) {
			$io->error('Drift check failed: '.$e->getMessage());

			return 2;
		}

		$drifts = $changeSet->drifts();

		if ('json' === $format) {
			$output->writeln(json_encode([
				'driftCount' => count($drifts),
				'items' => array_map(static fn ($item): array => $item->toArray(), $drifts),
			], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
		} elseif ('github' === $format) {
			foreach ($drifts as $item) {
				$output->writeln(sprintf('::warning::[DRIFT] %s (%s): %s', $item->ref->id(), $item->ref->type, $item->reason));
			}
		} else {
			if ([] === $drifts) {
				$io->success('No unmanaged configuration drift detected.');
			} else {
				$io->warning(sprintf('%d unmanaged drift item(s) detected.', count($drifts)));
				$io->table(
					['Type', 'Site', 'Key', 'Reason'],
					array_map(static fn ($item): array => [$item->ref->type, $item->ref->siteKey, $item->ref->key, $item->reason], $drifts),
				);
			}
		}

		return [] !== $drifts ? 3 : 0;
	}
}

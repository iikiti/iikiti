<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Config;

use iikiti\CMS\Transfer\ChangeSet\ChangeAction;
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

#[AsCommand(
	name: 'iikiti:config:diff',
	description: 'Compute the 3-way diff between GitOps manifests and the database (exit 0 none, 1 diff, 2 error).',
)]
final class ConfigDiffCommand extends Command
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
			$types = $this->managedTypes($loaded['config']);
			$current = $this->repository->loadCurrentItems($types);
			$baseState = $this->stateStore->loadForSource('git');
			$changeSet = $this->planner->plan('git', $loaded['items'], $current, $baseState);
		} catch (\Throwable $e) {
			$io->error('Config diff failed: '.$e->getMessage());

			return 2;
		}

		if ('json' === $format) {
			$output->writeln(json_encode($changeSet->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
		} elseif ('github' === $format) {
			foreach ($changeSet->items as $item) {
				if (ChangeAction::UNCHANGED === $item->action) {
					continue;
				}
				$level = ChangeAction::CONFLICT === $item->action ? 'error' : 'notice';
				$output->writeln(sprintf('::%s::[%s] %s (%s) %s', $level, strtoupper($item->action->value), $item->ref->id(), $item->ref->type, $item->reason));
			}
		} else {
			$rows = [];
			foreach ($changeSet->items as $item) {
				if (ChangeAction::UNCHANGED === $item->action) {
					continue;
				}
				$rows[] = [$item->action->value, $item->ref->type, $item->ref->siteKey, $item->ref->key, $item->reason];
			}
			if ([] === $rows) {
				$io->success('No differences detected.');
			} else {
				$io->table(['Action', 'Type', 'Site', 'Key', 'Reason'], $rows);
			}
		}

		return $changeSet->hasChanges() ? 1 : 0;
	}

	/** @param array<string, mixed> $config
	 * @return list<string>
	 */
	private function managedTypes(array $config): array
	{
		$managed = $config['managedTypes'] ?? [];
		if (is_array($managed) && [] !== $managed) {
			return array_values(array_filter(array_keys($managed), 'is_string'));
		}

		return $this->codecs->types(gitOpsOnly: true);
	}
}

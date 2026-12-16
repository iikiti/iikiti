<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Plugin;

use iikiti\CMS\Plugin\PluginManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:plugin:migrate-db',
	description: 'Run, inspect, or revert namespace-scoped database migrations for a plugin.',
)]
final class MigrateDbCommand extends Command
{
	public function __construct(
		private readonly PluginManager $pluginManager,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addArgument('slug', InputArgument::OPTIONAL, 'Target plugin slug.')->
			addOption('all', null, InputOption::VALUE_NONE, 'Run pending migrations for all installed plugins with active sites.')->
			addOption('status', null, InputOption::VALUE_NONE, 'Show migration status without executing.')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview migrations without modifying the database.')->
			addOption('down', null, InputOption::VALUE_NONE, 'Revert all executed migrations for the specified plugin (requires --force).')->
			addOption('force', 'f', InputOption::VALUE_NONE, 'Confirm destructive --down rollback.');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$slug = $input->getArgument('slug');
		$all = (bool) $input->getOption('all');
		$statusOnly = (bool) $input->getOption('status');
		$dryRun = (bool) $input->getOption('dry-run');
		$down = (bool) $input->getOption('down');
		$force = (bool) $input->getOption('force');

		if ($down) {
			if (!is_string($slug) || '' === trim($slug) || $all) {
				$io->error('--down requires a single explicit plugin slug (cannot be combined with --all).');

				return Command::INVALID;
			}
			if (!$force && !$dryRun) {
				$io->error('--down permanently drops plugin tables/data and requires --force (or --dry-run).');

				return Command::INVALID;
			}
		}

		$slugs = [];
		if (is_string($slug) && '' !== trim($slug)) {
			$slugs = [trim($slug)];
		} elseif ($all) {
			foreach ($this->pluginManager->getInstalled() as $installedSlug => $info) {
				$isAppScoped = in_array($info['manifest']->scope, [\iikiti\CMS\Plugin\PluginManifest::SCOPE_APPLICATION, \iikiti\CMS\Plugin\PluginManifest::SCOPE_BOTH], true);
				$isActive = [] !== $this->pluginManager->getActiveSites($installedSlug) ||
					($isAppScoped && [] !== $this->pluginManager->getActiveApplications($installedSlug));
				if ($isActive) {
					$slugs[] = $installedSlug;
				}
			}
		} else {
			$io->error('Specify a plugin <slug> or --all.');

			return Command::INVALID;
		}

		foreach ($slugs as $targetSlug) {
			if ($statusOnly) {
				$status = $this->pluginManager->getMigrationStatus($targetSlug);
				if (null === $status) {
					continue;
				}
				$io->writeln(sprintf(
					'%s: %d available, %d executed, %d pending',
					$status->slug,
					count($status->available),
					count($status->executed),
					count($status->pending),
				));
				continue;
			}

			$result = $this->pluginManager->migratePluginDb($targetSlug, $down, $dryRun);
			$io->writeln(sprintf('[%s] %s (%s)', $result->slug, $result->message, $result->direction));
		}

		$io->success('Done.');

		return Command::SUCCESS;
	}
}

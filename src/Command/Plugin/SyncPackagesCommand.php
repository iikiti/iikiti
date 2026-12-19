<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Plugin;

use iikiti\CMS\Plugin\PluginManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:plugin:sync-packages',
	description: 'Synchronize isolated plugin Composer and JS (Bun/npm) packages for all active plugins.',
)]
final class SyncPackagesCommand extends Command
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
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Show required packages without running Composer or Bun/npm.')->
			addOption('composer-only', null, InputOption::VALUE_NONE, 'Only sync PHP Composer packages.')->
			addOption('npm-only', null, InputOption::VALUE_NONE, 'Only sync JS (Bun/npm) packages.')->
			addOption('include-opt-in', null, InputOption::VALUE_NONE, 'Include all opt-in plugins even outside dev/local environments.');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$dryRun = (bool) $input->getOption('dry-run');
		$composerOnly = (bool) $input->getOption('composer-only');
		$npmOnly = (bool) $input->getOption('npm-only');

		if ($composerOnly && $npmOnly) {
			$io->error('Options --composer-only and --npm-only cannot be used together.');

			return Command::INVALID;
		}

		$syncComposer = !$npmOnly;
		$syncNpm = !$composerOnly;
		$includeOptIn = (bool) $input->getOption('include-opt-in');

		$results = $this->pluginManager->syncPluginPackages(
			extraActiveSlugs: [],
			dryRun: $dryRun,
			syncComposer: $syncComposer,
			syncNpm: $syncNpm,
			includeOptIn: $includeOptIn,
		);

		if (null !== $results['composer']) {
			$io->section('PHP (Composer) Plugin Packages');
			$io->text($results['composer']->message);
			foreach ($results['composer']->requiredPackages as $pkg => $constraint) {
				$io->writeln(sprintf('  - %s: %s', $pkg, $constraint));
			}
		}

		if (null !== $results['npm']) {
			$io->section('JS (Bun/npm) Plugin Packages');
			$io->text($results['npm']->message);
			foreach ($results['npm']->requiredPackages as $pkg => $constraint) {
				$io->writeln(sprintf('  - %s: %s', $pkg, $constraint));
			}
		}

		$io->success($dryRun ? 'Dry-run complete.' : 'Plugin packages synchronized.');

		return Command::SUCCESS;
	}
}

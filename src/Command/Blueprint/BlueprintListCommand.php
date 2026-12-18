<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Blueprint;

use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Transfer\Blueprint\SiteBlueprintRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:blueprint:list',
	description: 'List available curated starter site blueprints and plugin availability.',
)]
final class BlueprintListCommand extends Command
{
	public function __construct(
		private readonly SiteBlueprintRegistry $registry,
		private readonly PluginManager $pluginManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('json', null, InputOption::VALUE_NONE, 'Output blueprints as JSON.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$installed = $this->pluginManager->getInstalled();
		$blueprints = $this->registry->all();

		if ((bool) $input->getOption('json')) {
			$data = [];
			foreach ($blueprints as $blueprint) {
				$plugins = array_map(
					static fn (string $slug): array => [
						'slug' => $slug,
						'installed' => isset($installed[$slug]),
						'name' => isset($installed[$slug]) ? $installed[$slug]['manifest']->name : $slug,
					],
					$blueprint->recommendedPlugins,
				);
				$data[] = $blueprint->toArray($this->registry->summarizeCounts($blueprint), $plugins);
			}
			$output->writeln(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		if ([] === $blueprints) {
			$io->warning('No starter site blueprints found.');

			return Command::SUCCESS;
		}

		$rows = [];
		foreach ($blueprints as $blueprint) {
			$counts = $this->registry->summarizeCounts($blueprint);
			$total = array_sum($counts);
			$pluginSummary = array_map(
				static fn (string $slug): string => sprintf('%s [%s]', $slug, isset($installed[$slug]) ? 'installed' : 'missing'),
				$blueprint->recommendedPlugins,
			);
			$rows[] = [
				$blueprint->slug,
				$blueprint->name,
				$blueprint->category,
				(string) $total,
				implode("\n", $pluginSummary),
			];
		}

		$io->table(['Slug', 'Name', 'Category', 'Records', 'Recommended Plugins'], $rows);

		return Command::SUCCESS;
	}
}

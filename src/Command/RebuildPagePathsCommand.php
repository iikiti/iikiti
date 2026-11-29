<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use iikiti\CMS\Web\Page\PagePathManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:pages:rebuild-paths',
	description: 'Recomputes hierarchical page_path and page_route_paths entries for pages.',
)]
final class RebuildPagePathsCommand extends Command
{
	public function __construct(
		private readonly PagePathManager $pathManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('site-id', null, InputOption::VALUE_REQUIRED, 'Limit rebuild to a specific site ID');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$rawSite = $input->getOption('site-id');
		$siteId = is_numeric($rawSite) ? (int) $rawSite : null;
		$count = $this->pathManager->rebuildAllForSite($siteId);
		$output->writeln(sprintf('Rebuilt paths for %d root page tree(s).', $count));

		return Command::SUCCESS;
	}
}

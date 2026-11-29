<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use iikiti\CMS\Web\BlockEditor\Reusable\ReusableBlockUsageIndexer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:reusable-blocks:rebuild-usage',
	description: 'Rebuilds the reusable_block_usages inverted index across all templates, pages, shells, and reusable blocks.',
)]
final class RebuildReusableBlockUsageCommand extends Command
{
	public function __construct(
		private readonly ReusableBlockUsageIndexer $indexer,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$count = $this->indexer->rebuildAll();
		$io->success(sprintf('Rebuilt reusable block usage index across %d context(s).', $count));

		return Command::SUCCESS;
	}
}

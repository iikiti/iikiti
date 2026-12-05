<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use iikiti\CMS\Security\SectionAccessManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:access:rebuild-effective',
	description: 'Recompute materialized section_effective_access rows for all pages and DAM folders.',
)]
final class RebuildEffectiveAccessCommand extends Command
{
	public function __construct(
		private readonly SectionAccessManager $sectionAccessManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('site', null, InputOption::VALUE_REQUIRED, 'Limit rebuild to a specific site ID.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteOption = $input->getOption('site');
		$siteId = null !== $siteOption && '' !== trim((string) $siteOption) ? (int) $siteOption : null;

		$count = $this->sectionAccessManager->rebuildAllForSite($siteId);
		$io->success(sprintf('Rebuilt effective access for %d object(s).', $count));

		return Command::SUCCESS;
	}
}

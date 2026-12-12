<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Command;

use iikiti\CMS\Privacy\DataSubjectContributorRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:privacy:contributors:list',
	description: 'List all registered DataSubjectContributorInterface services and their personal data categories.',
)]
final class ListDataSubjectContributorsCommand extends Command
{
	public function __construct(
		private readonly DataSubjectContributorRegistry $registry,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$rows = [];
		foreach ($this->registry->all() as $contributor) {
			$categories = array_map(
				static fn ($c): string => sprintf('%s (%s)', $c->categoryKey, $c->legalBasis),
				$contributor->getDataCategories(),
			);
			$rows[] = [
				$contributor->getContributorKey(),
				$contributor->getPluginSlug(),
				(string) $contributor->getExecutionPriority(),
				$contributor->getLabel(),
				implode(', ', $categories),
			];
		}

		$io->table(['Key', 'Plugin', 'Priority', 'Label', 'Categories'], $rows);

		return Command::SUCCESS;
	}
}

<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\RevisionManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:content:revisions:diff',
	description: 'Diff two revisions (or revision vs draft/published) for a content target.',
)]
final class RevisionsDiffCommand extends Command
{
	public function __construct(
		private readonly RevisionManager $manager,
		private readonly EntityManagerInterface $entityManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->addArgument('type', InputArgument::REQUIRED, 'Target type')
			->addArgument('id', InputArgument::REQUIRED, 'Target ID')
			->addArgument('from', InputArgument::REQUIRED, 'From revision number, "draft", or "published"')
			->addArgument('to', InputArgument::REQUIRED, 'To revision number, "draft", or "published"')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output raw JSON')
			->addOption('as-user', null, InputOption::VALUE_REQUIRED, 'User ID for permission checks');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$user = ContentRevisionCommandSupport::requireUser($this->entityManager, $input->getOption('as-user'));
		$result = $this->manager->diff(
			(string) $input->getArgument('type'),
			(int) $input->getArgument('id'),
			(string) $input->getArgument('from'),
			(string) $input->getArgument('to'),
			$user,
		);

		if (true === $input->getOption('json')) {
			$output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		$io = new SymfonyStyle($input, $output);
		$diff = $result['diff'];
		$io->section(sprintf('Block changes (%d%s)', count($diff['blocks']), true === $diff['truncated'] ? ', truncated' : ''));
		foreach ($diff['blocks'] as $change) {
			$io->writeln(sprintf(' - [%s] %s (%s)%s', $change['kind'], $change['blockId'], $change['blockType'], isset($change['path']) ? ' '.$change['path'] : ''));
		}
		$io->section(sprintf('Settings changes (%d)', count($diff['settings'])));
		foreach ($diff['settings'] as $change) {
			$io->writeln(sprintf(' - [%s] %s', $change['kind'], $change['path']));
		}

		return Command::SUCCESS;
	}
}

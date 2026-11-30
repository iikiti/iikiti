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
	name: 'iikiti:content:revisions:show',
	description: 'Show a full content revision snapshot.',
)]
final class RevisionsShowCommand extends Command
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
			->addArgument('number', InputArgument::REQUIRED, 'Revision number')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output raw JSON')
			->addOption('as-user', null, InputOption::VALUE_REQUIRED, 'User ID for permission checks');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$user = ContentRevisionCommandSupport::requireUser($this->entityManager, $input->getOption('as-user'));
		$revision = $this->manager->get(
			(string) $input->getArgument('type'),
			(int) $input->getArgument('id'),
			(int) $input->getArgument('number'),
			$user,
		);

		if (true === $input->getOption('json')) {
			$output->writeln(json_encode($revision, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		$io = new SymfonyStyle($input, $output);
		$io->definitionList(
			['Revision' => '#'.$revision['revisionNumber']],
			['Kind' => $revision['kind']],
			['State' => $revision['state']],
			['Author' => $revision['authorLabel'] ?? 'Redacted/System'],
			['Created' => $revision['createdDate']],
			['Hash' => $revision['contentHash']],
			['Note' => $revision['changeNote'] ?? '-'],
		);

		return Command::SUCCESS;
	}
}

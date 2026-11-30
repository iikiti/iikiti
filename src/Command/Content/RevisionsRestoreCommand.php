<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:content:revisions:restore',
	description: 'Restore a content target to a historical revision (creates a new revision).',
)]
final class RevisionsRestoreCommand extends Command
{
	public function __construct(
		private readonly RevisionManager $manager,
		private readonly EntityManagerInterface $entityManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('type', InputArgument::REQUIRED, 'Target type')->
			addArgument('id', InputArgument::REQUIRED, 'Target ID')->
			addArgument('number', InputArgument::REQUIRED, 'Revision number to restore')->
			addOption('as-user', null, InputOption::VALUE_REQUIRED, 'Acting user ID (required)')->
			addOption('scope', null, InputOption::VALUE_REQUIRED, 'Restore scope: both|blocks|settings', 'both')->
			addOption('note', null, InputOption::VALUE_REQUIRED, 'Optional change note')->
			addOption('publish', null, InputOption::VALUE_NONE, 'Also publish after restoring');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$user = ContentRevisionCommandSupport::requireUser($this->entityManager, $input->getOption('as-user'));
		$scope = RestoreScope::from((string) $input->getOption('scope'));
		$note = $input->getOption('note');

		$result = $this->manager->restore(
			(string) $input->getArgument('type'),
			(int) $input->getArgument('id'),
			(int) $input->getArgument('number'),
			$user,
			$scope,
			is_string($note) ? $note : null,
			(bool) $input->getOption('publish'),
		);

		$io->success(sprintf(
			'Restored %s #%s to revision #%s (new revision #%d, epoch %d%s).',
			(string) $input->getArgument('type'),
			(string) $input->getArgument('id'),
			(string) $input->getArgument('number'),
			$result['revisionNumber'],
			$result['epoch'],
			true === $result['published'] ? ', published' : '',
		));

		return Command::SUCCESS;
	}
}

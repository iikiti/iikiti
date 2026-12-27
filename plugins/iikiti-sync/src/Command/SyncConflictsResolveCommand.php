<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Command;

use iikiti\Extension\Sync\Service\SyncConflictManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:sync:conflicts:resolve',
	description: 'Resolve an open quarantined sync conflict.',
)]
final class SyncConflictsResolveCommand extends Command
{
	public function __construct(
		private readonly SyncConflictManager $conflicts,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('id', InputArgument::REQUIRED, 'Conflict ID.')->
			addOption('winner', null, InputOption::VALUE_REQUIRED, 'Winning side: local|remote.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$idRaw = (string) $input->getArgument('id');
		$winner = strtolower((string) $input->getOption('winner'));

		if (!ctype_digit($idRaw)) {
			$io->error('Conflict ID must be a positive integer.');

			return Command::FAILURE;
		}

		try {
			$this->conflicts->markResolved((int) $idRaw, $winner, 'system');
		} catch (\InvalidArgumentException $e) {
			$io->error($e->getMessage());

			return Command::FAILURE;
		}

		$io->success(sprintf('Resolved conflict #%s with winner "%s".', $idRaw, $winner));

		return Command::SUCCESS;
	}
}

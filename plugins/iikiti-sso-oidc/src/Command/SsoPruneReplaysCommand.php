<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Command;

use iikiti\Extension\SsoOidc\Repository\SsoReplayAssertionRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:sso:prune-replays', description: 'Prune expired SSO assertion replay records.')]
final class SsoPruneReplaysCommand extends Command
{
	public function __construct(
		private readonly SsoReplayAssertionRepository $replayAssertions,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$deleted = $this->replayAssertions->pruneExpired();
		$io->success(sprintf('Pruned %d expired SSO replay assertion record(s).', $deleted));

		return Command::SUCCESS;
	}
}

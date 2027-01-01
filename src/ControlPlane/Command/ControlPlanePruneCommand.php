<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Command;

use iikiti\CMS\ControlPlane\Transport\NonceReplayGuard;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:control-plane:prune',
	description: 'Prune expired Control Plane nonces, enrollment tokens, and SSO handoff codes.',
)]
final class ControlPlanePruneCommand extends Command
{
	public function __construct(
		private readonly NonceReplayGuard $nonceGuard,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$pruned = $this->nonceGuard->pruneControlPlaneExpired();
		$io->success(sprintf('Pruned %d expired Control Plane nonce/token/handoff rows.', $pruned));

		return Command::SUCCESS;
	}
}

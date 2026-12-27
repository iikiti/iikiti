<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Command;

use iikiti\Extension\Sync\Service\RemoteRegistryService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:sync:remote:remove',
	description: 'Remove a configured iikiti-sync remote environment.',
)]
final class SyncRemoteRemoveCommand extends Command
{
	public function __construct(
		private readonly RemoteRegistryService $remotes,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('label', InputArgument::REQUIRED, 'Remote label to remove.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$label = (string) $input->getArgument('label');
		if (!$this->remotes->removeRemote($label)) {
			$io->warning(sprintf('Sync remote "%s" was not found.', $label));

			return Command::FAILURE;
		}
		$io->success(sprintf('Removed sync remote "%s".', $label));

		return Command::SUCCESS;
	}
}

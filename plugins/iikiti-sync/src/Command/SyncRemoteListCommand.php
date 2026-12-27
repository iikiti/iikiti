<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Command;

use iikiti\Extension\Sync\Service\RemoteRegistryService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:sync:remote:list',
	description: 'List configured iikiti-sync remote environments.',
)]
final class SyncRemoteListCommand extends Command
{
	public function __construct(
		private readonly RemoteRegistryService $remotes,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$rows = $this->remotes->listRemotes();
		if ([] === $rows) {
			$io->info('No sync remotes configured.');

			return Command::SUCCESS;
		}
		$io->table(
			['ID', 'Label', 'Instance ID', 'Base URL', 'Enabled'],
			array_map(static fn (array $r): array => [(string) $r['id'], (string) $r['label'], (string) $r['instance_id'], (string) $r['base_url'], (bool) $r['enabled'] ? 'yes' : 'no'], $rows),
		);

		return Command::SUCCESS;
	}
}

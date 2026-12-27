<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Backup;

use iikiti\CMS\Backup\BackupDestinationRegistry;
use iikiti\CMS\Backup\BackupService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:backup:list',
	description: 'List encrypted backup snapshots on a destination.',
)]
final class BackupListCommand extends Command
{
	public function __construct(
		private readonly BackupDestinationRegistry $destinations,
		private readonly BackupService $backups,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('destination', null, InputOption::VALUE_REQUIRED, 'Backup destination name.', 'local');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$dest = $this->destinations->get((string) $input->getOption('destination'));
		$snapshots = $this->backups->listSnapshots($dest);
		if ([] === $snapshots) {
			$io->info('No backup snapshots found.');

			return Command::SUCCESS;
		}
		$io->table(
			['Snapshot ID', 'Created At', 'Prefix'],
			array_map(static fn (array $s): array => [$s['snapshotId'], $s['createdAt']->format(\DateTimeInterface::ATOM), $s['prefix']], $snapshots),
		);

		return Command::SUCCESS;
	}
}

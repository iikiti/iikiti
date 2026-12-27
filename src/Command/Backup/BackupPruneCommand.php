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
	name: 'iikiti:backup:prune',
	description: 'Prune expired backup snapshots (GFS) and garbage-collect unreferenced blobs (DR host only).',
)]
final class BackupPruneCommand extends Command
{
	public function __construct(
		private readonly BackupDestinationRegistry $destinations,
		private readonly BackupService $backups,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('destination', null, InputOption::VALUE_REQUIRED, 'Backup destination name.', 'local')->
			addOption('keep-daily', null, InputOption::VALUE_REQUIRED, 'Daily snapshots to retain.', '7')->
			addOption('keep-weekly', null, InputOption::VALUE_REQUIRED, 'Weekly snapshots to retain.', '4')->
			addOption('keep-monthly', null, InputOption::VALUE_REQUIRED, 'Monthly snapshots to retain.', '12')->
			addOption('grace-days', null, InputOption::VALUE_REQUIRED, 'Minimum unreferenced blob grace period in days.', '7');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$dest = $this->destinations->get((string) $input->getOption('destination'));
		$result = $this->backups->prune(
			$dest,
			(int) $input->getOption('keep-daily'),
			(int) $input->getOption('keep-weekly'),
			(int) $input->getOption('keep-monthly'),
			(int) $input->getOption('grace-days'),
		);

		$io->success(sprintf('Pruned %d snapshot(s) and garbage-collected %d blob(s).', $result['prunedSnapshots'], $result['deletedBlobs']));

		return Command::SUCCESS;
	}
}

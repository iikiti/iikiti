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
	name: 'iikiti:backup:create',
	description: 'Create an encrypted, signed whole-instance backup snapshot.',
)]
final class BackupCreateCommand extends Command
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
			addOption('instance-id', null, InputOption::VALUE_REQUIRED, 'Instance identifier.', 'default');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$encPub = $this->readEnv('BACKUP_PUBLIC_KEY');
		$signPriv = $this->readEnv('BACKUP_SIGNING_KEY');
		$indexKey = $this->readEnv('BACKUP_INDEX_KEY');

		if ('' === $encPub || '' === $signPriv || '' === $indexKey) {
			$io->error('BACKUP_PUBLIC_KEY, BACKUP_SIGNING_KEY, and BACKUP_INDEX_KEY must be set.');

			return Command::FAILURE;
		}

		try {
			$dest = $this->destinations->get((string) $input->getOption('destination'));
			$manifest = $this->backups->create($dest, [
				'encryptionPublic' => $encPub,
				'signingPrivate' => $signPriv,
				'indexKey' => $indexKey,
			], (string) $input->getOption('instance-id'));
		} catch (\Throwable $e) {
			$io->error('Backup failed: '.$e->getMessage());

			return Command::FAILURE;
		}

		$io->success(sprintf('Created backup snapshot "%s".', (string) $manifest['snapshotId']));

		return Command::SUCCESS;
	}

	private function readEnv(string $name): string
	{
		$val = $_ENV[$name] ?? getenv($name);

		return is_string($val) ? $val : '';
	}
}

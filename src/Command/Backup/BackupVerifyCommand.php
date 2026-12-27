<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Backup;

use iikiti\CMS\Backup\BackupDestinationRegistry;
use iikiti\CMS\Backup\BackupService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:backup:verify',
	description: 'Verify an encrypted backup snapshot (shallow or --deep on DR host).',
)]
final class BackupVerifyCommand extends Command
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
			addArgument('snapshot', InputArgument::REQUIRED, 'Snapshot prefix (e.g. snapshots/default/<id>).')->
			addOption('destination', null, InputOption::VALUE_REQUIRED, 'Backup destination name.', 'local')->
			addOption('deep', null, InputOption::VALUE_NONE, 'Decrypt and verify plaintext SHA-256 (requires BACKUP_PRIVATE_KEY).');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$deep = (bool) $input->getOption('deep');
		$signPub = $this->readEnv('BACKUP_SIGNING_PUBLIC_KEY');
		$encPub = $this->readEnv('BACKUP_PUBLIC_KEY');
		$encPriv = $this->readEnv('BACKUP_PRIVATE_KEY');

		if ('' === $signPub) {
			$io->error('BACKUP_SIGNING_PUBLIC_KEY must be set.');

			return Command::FAILURE;
		}

		try {
			$dest = $this->destinations->get((string) $input->getOption('destination'));
			$result = $this->backups->verify(
				$dest,
				(string) $input->getArgument('snapshot'),
				$signPub,
				'' !== $encPub ? $encPub : null,
				'' !== $encPriv ? $encPriv : null,
				$deep,
			);
		} catch (\Throwable $e) {
			$io->error('Verification failed: '.$e->getMessage());

			return Command::FAILURE;
		}

		$io->success(sprintf('Snapshot "%s" verified (%s, %d blob(s)).', $result['snapshotId'], $result['mode'], $result['verifiedBlobs']));

		return Command::SUCCESS;
	}

	private function readEnv(string $name): string
	{
		$val = $_ENV[$name] ?? getenv($name);

		return is_string($val) ? $val : '';
	}
}

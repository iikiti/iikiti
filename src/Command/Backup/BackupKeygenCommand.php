<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Backup;

use iikiti\CMS\Backup\BackupCrypto;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Generates fresh X25519 (encryption), Ed25519 (manifest signing), and HMAC
 * index keys for backups. Prints once and never writes keys to disk or repo.
 */
#[AsCommand(
	name: 'iikiti:backup:keygen',
	description: 'Generate backup encryption, signing, and blob-index keys (printed once).',
)]
final class BackupKeygenCommand extends Command
{
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$keys = BackupCrypto::generateKeys();

		$io->warning('Store BACKUP_PRIVATE_KEY strictly offline / on the DR host. Never commit keys to Git.');
		$output->writeln('BACKUP_PUBLIC_KEY='.$keys['encryptionPublic']);
		$output->writeln('BACKUP_PRIVATE_KEY='.$keys['encryptionPrivate']);
		$output->writeln('BACKUP_SIGNING_KEY='.$keys['signingPrivate']);
		$output->writeln('BACKUP_SIGNING_PUBLIC_KEY='.$keys['signingPublic']);
		$output->writeln('BACKUP_INDEX_KEY='.$keys['indexKey']);

		return Command::SUCCESS;
	}
}

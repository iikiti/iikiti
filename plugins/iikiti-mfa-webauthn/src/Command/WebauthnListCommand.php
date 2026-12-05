<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Command;

use iikiti\Extension\MfaWebauthn\Repository\WebauthnCredentialRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:webauthn:list', description: 'List active WebAuthn passkeys.')]
final class WebauthnListCommand extends Command
{
	public function __construct(
		private readonly WebauthnCredentialRepository $credentials,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('user-id', null, InputOption::VALUE_REQUIRED, 'Filter credentials by numeric user ID.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$userIdOpt = $input->getOption('user-id');
		if (null !== $userIdOpt && (!\is_string($userIdOpt) || !ctype_digit($userIdOpt))) {
			$io->error('--user-id must be a positive integer.');

			return Command::FAILURE;
		}
		$list = \is_string($userIdOpt) ?
			$this->credentials->findActiveByUserId((int) $userIdOpt) :
			$this->credentials->findBy(['revokedAt' => null], ['createdAt' => 'ASC']);

		if ([] === $list) {
			$io->info('No active WebAuthn credentials found.');

			return Command::SUCCESS;
		}

		$rows = [];
		foreach ($list as $cred) {
			$rows[] = [
				(string) $cred->getId(),
				(string) $cred->getUserId(),
				$cred->getLabel(),
				(string) $cred->getSignCount(),
				$cred->getCreatedAt()->format(\DateTimeInterface::ATOM),
				$cred->getLastUsedAt()?->format(\DateTimeInterface::ATOM) ?? '-',
			];
		}

		$io->table(['ID', 'User ID', 'Label', 'Sign Count', 'Created', 'Last Used'], $rows);

		return Command::SUCCESS;
	}
}

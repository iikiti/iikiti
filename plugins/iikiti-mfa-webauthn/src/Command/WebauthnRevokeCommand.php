<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\MfaWebauthn\Repository\WebauthnCredentialRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:webauthn:revoke', description: 'Revoke a WebAuthn passkey by numeric credential ID.')]
final class WebauthnRevokeCommand extends Command
{
	public function __construct(
		private readonly WebauthnCredentialRepository $credentials,
		private readonly EntityManagerInterface $entityManager,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('credentialId', InputArgument::REQUIRED, 'Numeric WebAuthn credential ID.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$idArg = $input->getArgument('credentialId');
		if (!\is_string($idArg) || !ctype_digit($idArg)) {
			$io->error('credentialId must be a numeric ID.');

			return Command::FAILURE;
		}

		$cred = $this->credentials->find((int) $idArg);
		if (null === $cred || $cred->isRevoked()) {
			$io->error(sprintf('Active WebAuthn credential #%s not found.', $idArg));

			return Command::FAILURE;
		}

		$cred->revoke();
		$this->entityManager->flush();
		$this->auditRecorder?->record(
			summary: sprintf('Revoked WebAuthn credential #%d (%s) via CLI', $cred->getId(), $cred->getLabel()),
			action: 'webauthn_credential_revoked',
			objectType: 'webauthn_credentials',
			objectId: $cred->getId(),
			details: ['user_id' => $cred->getUserId(), 'label' => $cred->getLabel()],
			actorType: 'system',
		);
		$io->success(sprintf('Revoked WebAuthn credential #%d (%s).', $cred->getId(), $cred->getLabel()));

		return Command::SUCCESS;
	}
}

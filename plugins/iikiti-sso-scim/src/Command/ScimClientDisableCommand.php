<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Repository\ScimClientRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:scim:client:disable',
	description: 'Break-glass command to immediately disable a SCIM provisioning client.',
)]
final class ScimClientDisableCommand extends Command
{
	public function __construct(
		private readonly ScimClientRepository $clients,
		private readonly EntityManagerInterface $entityManager,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('id', InputArgument::REQUIRED, 'SCIM client ID');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$id = (int) $input->getArgument('id');
		$client = $this->clients->find($id);
		if (!$client instanceof ScimClient) {
			$io->error(sprintf('SCIM client #%d not found.', $id));

			return Command::FAILURE;
		}

		$client->setEnabled(false);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Disabled SCIM client "%s" (#%d) via CLI', $client->getName(), $id),
			action: 'scim_client_updated',
			objectType: 'ScimClient',
			objectId: $id,
			details: ['enabled' => false, 'source' => 'cli'],
			actorType: 'system',
			siteId: $client->getSiteId() > 0 ? $client->getSiteId() : null,
		);

		$io->success(sprintf('SCIM client "%s" (#%d) disabled.', $client->getName(), $id));

		return Command::SUCCESS;
	}
}

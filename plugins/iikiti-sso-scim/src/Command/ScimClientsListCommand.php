<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Command;

use iikiti\Extension\SsoScim\Repository\ScimClientRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:scim:clients:list',
	description: 'List configured SCIM 2.0 provisioning clients.',
)]
final class ScimClientsListCommand extends Command
{
	public function __construct(
		private readonly ScimClientRepository $clients,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$rows = [];
		foreach ($this->clients->findAll() as $client) {
			$rows[] = [
				(string) $client->getId(),
				(string) $client->getSiteId(),
				$client->getName(),
				$client->isEnabled() ? 'yes' : 'no',
				$client->getTokenPrefix().'…',
				$client->getTokenLastUsedAt()?->format(\DateTimeInterface::ATOM) ?? 'never',
			];
		}

		$io->table(['ID', 'Site', 'Name', 'Enabled', 'Token', 'Last Used'], $rows);

		return Command::SUCCESS;
	}
}

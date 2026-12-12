<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\User;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\UserDeactivationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:user:deactivate',
	description: 'Deactivate a CMS user account and immediately revoke all sessions and API tokens.',
)]
final class UserDeactivateCommand extends Command
{
	public function __construct(
		private readonly UserRepository $users,
		private readonly UserDeactivationService $deactivationService,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('identifier', InputArgument::REQUIRED, 'User ID or username');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$identifier = (string) $input->getArgument('identifier');

		$user = ctype_digit($identifier) ?
			$this->users->find((int) $identifier) :
			$this->users->loadUserByUsername($identifier);

		if (!$user instanceof User) {
			$io->error(sprintf('User "%s" not found.', $identifier));

			return Command::FAILURE;
		}

		try {
			$this->deactivationService->deactivate($user, 'cli', actorType: 'system');
		} catch (\DomainException $e) {
			$io->error($e->getMessage());

			return Command::FAILURE;
		}

		$io->success(sprintf('User "%s" (#%d) deactivated; sessions and API tokens revoked.', (string) $user->getUsername(), (int) $user->getId()));

		return Command::SUCCESS;
	}
}

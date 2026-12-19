<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Command;

use iikiti\Extension\WebPush\Crypto\VapidKeyManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:web-push:vapid:generate',
	description: 'Generate or rotate the VAPID ECDSA P-256 keypair for a site.',
)]
final class VapidGenerateCommand extends Command
{
	public function __construct(
		private readonly VapidKeyManager $vapidKeyManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Target site ID')->
			addOption('subject', null, InputOption::VALUE_REQUIRED, 'VAPID subject (mailto: or https:// URL)')->
			addOption('rotate', null, InputOption::VALUE_NONE, 'Rotate existing active keypair (transitioning old key to retiring)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteId = (int) $input->getOption('site');
		$subject = trim((string) $input->getOption('subject'));
		$rotate = (bool) $input->getOption('rotate');

		if ($siteId <= 0) {
			$io->error('A positive --site ID is required.');

			return Command::INVALID;
		}
		if (!VapidKeyManager::isValidSubject($subject)) {
			$io->error('A valid --subject (mailto: email or https:// URL) is required.');

			return Command::INVALID;
		}

		$key = $this->vapidKeyManager->generate($siteId, $subject, $rotate, 'system');
		$io->success(sprintf(
			'VAPID key ready for site %d (id=%d, status=%s, publicKey=%s).',
			$siteId,
			(int) $key->getId(),
			$key->getStatus(),
			$key->getPublicKey(),
		));

		return Command::SUCCESS;
	}
}

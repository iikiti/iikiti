<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Command;

use iikiti\Extension\Sync\Service\RemoteRegistryService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:sync:remote:add',
	description: 'Register a remote environment for iikiti-sync.',
)]
final class SyncRemoteAddCommand extends Command
{
	public function __construct(
		private readonly RemoteRegistryService $remotes,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('label', InputArgument::REQUIRED, 'Short label (e.g. staging, prod).')->
			addOption('instance-id', null, InputOption::VALUE_REQUIRED, 'Remote instance UUID.')->
			addOption('url', null, InputOption::VALUE_REQUIRED, 'Remote HTTPS base URL.')->
			addOption('credential-env', null, InputOption::VALUE_REQUIRED, 'Environment variable holding the peer service credential.', 'SYNC_PEER_CREDENTIAL');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$label = (string) $input->getArgument('label');
		$instanceId = (string) $input->getOption('instance-id');
		$url = (string) $input->getOption('url');
		$credEnv = (string) $input->getOption('credential-env');
		$cred = $_ENV[$credEnv] ?? getenv($credEnv);
		if (!is_string($cred) || '' === trim($cred)) {
			$io->error(sprintf('Environment variable "%s" is empty or unset.', $credEnv));

			return Command::FAILURE;
		}

		try {
			$id = $this->remotes->addRemote($label, $instanceId, $url, $cred);
		} catch (\Throwable $e) {
			$io->error($e->getMessage());

			return Command::FAILURE;
		}

		$io->success(sprintf('Registered sync remote "%s" (#%d).', $label, $id));

		return Command::SUCCESS;
	}
}

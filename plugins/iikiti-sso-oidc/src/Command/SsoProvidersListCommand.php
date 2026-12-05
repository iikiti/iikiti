<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Command;

use iikiti\Extension\SsoOidc\Repository\SsoProviderRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:sso:providers:list', description: 'List configured Enterprise SSO providers.')]
final class SsoProvidersListCommand extends Command
{
	public function __construct(
		private readonly SsoProviderRepository $providers,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$list = $this->providers->findBy([], ['siteId' => 'ASC', 'priority' => 'ASC']);
		if ([] === $list) {
			$io->info('No SSO providers configured.');

			return Command::SUCCESS;
		}

		$rows = [];
		foreach ($list as $provider) {
			$rows[] = [
				(string) $provider->getId(),
				0 === $provider->getSiteId() ? 'global (0)' : (string) $provider->getSiteId(),
				$provider->getSlug(),
				$provider->getProtocol(),
				$provider->isEnabled() ? 'yes' : 'no',
				$provider->isAllowJitProvisioning() ? 'yes' : 'no',
				$provider->getMfaBypassMode(),
			];
		}

		$io->table(['ID', 'Site', 'Slug', 'Protocol', 'Enabled', 'JIT', 'MFA Bypass'], $rows);

		return Command::SUCCESS;
	}
}

<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Plugin;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:plugin:external:configure',
	description: 'Update tracking settings or credentials for an installed external plugin.',
)]
class ExternalConfigureCommand extends AbstractPluginCommand
{
	protected function configure(): void
	{
		$this->
			addArgument('slug', InputArgument::REQUIRED, 'The external plugin slug.')->
			addOption('git-mode', null, InputOption::VALUE_REQUIRED, 'Tracking mode: branch, tag, or release.')->
			addOption('git-ref', null, InputOption::VALUE_REQUIRED, 'Branch name or tag prefix to track.')->
			addOption('version-policy', null, InputOption::VALUE_REQUIRED, 'Version policy: all, exclude_major, patch_only, or pinned.')->
			addOption('allow-prerelease', null, InputOption::VALUE_REQUIRED, 'Include prereleases (true/false).')->
			addOption('git-token-env', null, InputOption::VALUE_REQUIRED, 'Environment variable containing a new HTTPS token.')->
			addOption('git-ssh-key-file', null, InputOption::VALUE_REQUIRED, 'Path to a new SSH deploy private key file.')->
			addOption('clear-credentials', null, InputOption::VALUE_NONE, 'Remove stored private repository credentials.');
		$this->configureSiteHostOption();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$slug = trim((string) $input->getArgument('slug'));
		$payload = [];

		if (null !== $input->getOption('git-mode')) {
			$payload['trackingMode'] = (string) $input->getOption('git-mode');
		}
		if (null !== $input->getOption('git-ref')) {
			$payload['trackedRef'] = (string) $input->getOption('git-ref');
		}
		if (null !== $input->getOption('version-policy')) {
			$payload['versionPolicy'] = (string) $input->getOption('version-policy');
		}
		if (null !== $input->getOption('allow-prerelease')) {
			$payload['allowPrerelease'] = filter_var($input->getOption('allow-prerelease'), FILTER_VALIDATE_BOOL);
		}
		if ((bool) $input->getOption('clear-credentials')) {
			$payload['clearCredentials'] = true;
		} else {
			$tokenEnv = $input->getOption('git-token-env');
			$sshKeyFile = $input->getOption('git-ssh-key-file');
			if (is_string($tokenEnv) && '' !== trim($tokenEnv)) {
				$token = getenv(trim($tokenEnv));
				if (false === $token || '' === $token) {
					$io->error(sprintf('Environment variable "%s" is empty or not set.', trim($tokenEnv)));

					return self::FAILURE;
				}
				$payload['authType'] = 'https_token';
				$payload['credentials'] = ['authType' => 'https_token', 'token' => $token];
			} elseif (is_string($sshKeyFile) && '' !== trim($sshKeyFile)) {
				if (!is_file($sshKeyFile) || !is_readable($sshKeyFile)) {
					$io->error(sprintf('SSH key file "%s" is not readable.', $sshKeyFile));

					return self::FAILURE;
				}
				$payload['authType'] = 'ssh_key';
				$payload['credentials'] = ['authType' => 'ssh_key', 'sshPrivateKey' => (string) file_get_contents($sshKeyFile)];
			}
		}

		try {
			$response = $this->requestApi('PUT', '/api/admin/plugins/external/'.rawurlencode($slug), $payload, siteHost: $this->siteHost($input));
			$io->success($this->operationMessage($response));
		} catch (\Throwable $exception) {
			$io->error($exception->getMessage());

			return self::FAILURE;
		}

		return self::SUCCESS;
	}
}

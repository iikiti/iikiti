<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Plugin;

use iikiti\CMS\Plugin\External\ExternalPluginWarning;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:plugin:install',
	description: 'Download and install a plugin from the store, a Git repository, or a local ZIP archive.',
)]
class InstallCommand extends AbstractPluginCommand
{
	protected function configure(): void
	{
		$this->
			addArgument('slug', InputArgument::OPTIONAL, 'The plugin slug to install (required for store installs).')->
			addOption('plugin-version', null, InputOption::VALUE_REQUIRED, 'Install a specific version (defaults to the latest).')->
			addOption('store', null, InputOption::VALUE_REQUIRED, 'Override the store URL (non-production only).')->
			addOption('force-conflicts', null, InputOption::VALUE_NONE, 'Enable despite declared plugin action conflicts; records an audit event.')->
			addOption('no-activate', null, InputOption::VALUE_NONE, 'Install without enabling the plugin.')->
			addOption('git', null, InputOption::VALUE_REQUIRED, 'Install from an external Git repository URL (HTTPS or SSH).')->
			addOption('git-mode', null, InputOption::VALUE_REQUIRED, 'Git tracking mode: branch, tag, or release.', 'tag')->
			addOption('git-ref', null, InputOption::VALUE_REQUIRED, 'Git branch name or tag prefix to track.')->
			addOption('version-policy', null, InputOption::VALUE_REQUIRED, 'Update policy: all, exclude_major, patch_only, or pinned.', 'exclude_major')->
			addOption('allow-prerelease', null, InputOption::VALUE_NONE, 'Include pre-release tags/releases.')->
			addOption('git-subpath', null, InputOption::VALUE_REQUIRED, 'Subdirectory inside a monorepo containing plugin.json.')->
			addOption('git-token-env', null, InputOption::VALUE_REQUIRED, 'Name of environment variable holding the HTTPS token/PAT.')->
			addOption('git-ssh-key-file', null, InputOption::VALUE_REQUIRED, 'Path to SSH deploy private key file.')->
			addOption('git-known-hosts-file', null, InputOption::VALUE_REQUIRED, 'Path to SSH known_hosts file for host key pinning.')->
			addOption('archive', null, InputOption::VALUE_REQUIRED, 'Install from a local custom .zip plugin archive.')->
			addOption('accept-unverified-risk', null, InputOption::VALUE_NONE, 'Acknowledge the unmonitored external plugin security warning.');
		$this->configureSiteOptions();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$slug = $input->getArgument('slug');
		$gitUrl = $input->getOption('git');
		$archivePath = $input->getOption('archive');

		if (is_string($gitUrl) && '' !== trim($gitUrl)) {
			return $this->installExternalGit($io, $input, trim($gitUrl), is_string($slug) ? $slug : null);
		}
		if (is_string($archivePath) && '' !== trim($archivePath)) {
			return $this->installExternalArchive($io, $input, trim($archivePath), is_string($slug) ? $slug : null);
		}

		if (!is_string($slug) || '' === trim($slug)) {
			$io->error('A plugin slug is required when installing from the store (or pass --git / --archive).');

			return self::FAILURE;
		}

		$version = $input->getOption('plugin-version');
		$storeUrl = $input->getOption('store');
		$activate = true !== $input->getOption('no-activate');
		$forceConflicts = (bool) $input->getOption('force-conflicts');
		$siteIds = $this->resolveSiteIds($input);

		try {
			$io->text(sprintf('Installing "%s"...', $slug));
			$response = $this->requestApi('POST', '/api/admin/plugins/install', [
				'slug' => $slug,
				'version' => $version,
				'sites' => $siteIds ?? [],
				'storeUrl' => $storeUrl,
				'activate' => $activate,
				'forceConflicts' => $forceConflicts,
			], siteHost: $this->siteHost($input));
			$io->success($this->operationMessage($response));
			$this->renderCategoryWarnings($io, $response);
		} catch (\Throwable $exception) {
			$io->error($exception->getMessage());

			return self::FAILURE;
		}

		return self::SUCCESS;
	}

	private function installExternalGit(SymfonyStyle $io, InputInterface $input, string $gitUrl, ?string $expectedSlug): int
	{
		if (!$this->confirmExternalWarning($io, $input)) {
			return self::FAILURE;
		}

		$credentials = null;
		$authType = 'none';
		$tokenEnv = $input->getOption('git-token-env');
		$sshKeyFile = $input->getOption('git-ssh-key-file');
		if (is_string($tokenEnv) && '' !== trim($tokenEnv)) {
			$token = getenv(trim($tokenEnv));
			if (false === $token || '' === $token) {
				$io->error(sprintf('Environment variable "%s" is empty or not set.', trim($tokenEnv)));

				return self::FAILURE;
			}
			$authType = 'https_token';
			$credentials = ['authType' => 'https_token', 'token' => $token];
		} elseif (is_string($sshKeyFile) && '' !== trim($sshKeyFile)) {
			if (!is_file($sshKeyFile) || !is_readable($sshKeyFile)) {
				$io->error(sprintf('SSH key file "%s" is not readable.', $sshKeyFile));

				return self::FAILURE;
			}
			$authType = 'ssh_key';
			$credentials = ['authType' => 'ssh_key', 'sshPrivateKey' => (string) file_get_contents($sshKeyFile)];
		}

		$knownHosts = null;
		$knownHostsFile = $input->getOption('git-known-hosts-file');
		if (is_string($knownHostsFile) && '' !== trim($knownHostsFile)) {
			if (!is_file($knownHostsFile) || !is_readable($knownHostsFile)) {
				$io->error(sprintf('SSH known_hosts file "%s" is not readable.', $knownHostsFile));

				return self::FAILURE;
			}
			$knownHosts = (string) file_get_contents($knownHostsFile);
		}

		$source = [
			'repoUrl' => $gitUrl,
			'trackingMode' => (string) $input->getOption('git-mode'),
			'trackedRef' => $input->getOption('git-ref'),
			'versionPolicy' => (string) $input->getOption('version-policy'),
			'allowPrerelease' => (bool) $input->getOption('allow-prerelease'),
			'subpath' => $input->getOption('git-subpath'),
			'authType' => $authType,
			'sshKnownHosts' => $knownHosts,
		];
		$siteIds = $this->resolveSiteIds($input) ?? [];
		$activate = true !== $input->getOption('no-activate');
		$forceConflicts = (bool) $input->getOption('force-conflicts');

		try {
			$previewRes = $this->requestApi('POST', '/api/admin/plugins/external/preview', [
				'provider' => 'git',
				'slug' => $expectedSlug,
				'mode' => 'install',
				'activate' => $activate,
				'sites' => $siteIds,
				'source' => $source,
				'credentials' => $credentials,
			], siteHost: $this->siteHost($input));
			$preview = is_array($previewRes['result'] ?? null) ? $previewRes['result'] : [];
			$expectedChecksum = $preview['expectedChecksum'] ?? null;
			$io->text(sprintf('Preview verified: %s (%s) [SHA-256: %s]', (string) ($preview['manifest']['slug'] ?? ''), (string) ($preview['manifest']['version'] ?? ''), (string) $expectedChecksum));

			$installRes = $this->requestApi('POST', '/api/admin/plugins/external/install', [
				'provider' => 'git',
				'sites' => $siteIds,
				'activate' => $activate,
				'forceConflicts' => $forceConflicts,
				'expectedChecksum' => $expectedChecksum,
				'acknowledgeSecurityWarning' => true,
				'source' => $source,
				'credentials' => $credentials,
			], siteHost: $this->siteHost($input));

			$io->success($this->operationMessage($installRes));
			$this->renderCategoryWarnings($io, $installRes);
		} catch (\Throwable $exception) {
			$io->error($exception->getMessage());

			return self::FAILURE;
		}

		return self::SUCCESS;
	}

	private function installExternalArchive(SymfonyStyle $io, InputInterface $input, string $archivePath, ?string $expectedSlug): int
	{
		if (!is_file($archivePath) || !is_readable($archivePath)) {
			$io->error(sprintf('Archive file "%s" does not exist or is not readable.', $archivePath));

			return self::FAILURE;
		}
		if (!$this->confirmExternalWarning($io, $input)) {
			return self::FAILURE;
		}

		$siteIds = $this->resolveSiteIds($input) ?? [];
		$activate = true !== $input->getOption('no-activate');
		$forceConflicts = (bool) $input->getOption('force-conflicts');

		try {
			$uploadRes = $this->uploadArchive($archivePath, $expectedSlug, $this->siteHost($input));
			$stagedUploadId = (string) ($uploadRes['stagedUploadId'] ?? '');
			$expectedChecksum = $uploadRes['expectedChecksum'] ?? null;

			$installRes = $this->requestApi('POST', '/api/admin/plugins/external/install', [
				'provider' => 'archive_upload',
				'sites' => $siteIds,
				'activate' => $activate,
				'forceConflicts' => $forceConflicts,
				'expectedChecksum' => $expectedChecksum,
				'acknowledgeSecurityWarning' => true,
				'source' => [
					'stagedUploadId' => $stagedUploadId,
					'expectedSlug' => $expectedSlug,
				],
			], siteHost: $this->siteHost($input));

			$io->success($this->operationMessage($installRes));
			$this->renderCategoryWarnings($io, $installRes);
		} catch (\Throwable $exception) {
			$io->error($exception->getMessage());

			return self::FAILURE;
		}

		return self::SUCCESS;
	}

	private function confirmExternalWarning(SymfonyStyle $io, InputInterface $input): bool
	{
		$io->warning([ExternalPluginWarning::TITLE, ExternalPluginWarning::MESSAGE]);
		if ((bool) $input->getOption('accept-unverified-risk')) {
			return true;
		}
		if (!$input->isInteractive()) {
			$io->error('Non-interactive external plugin installation requires --accept-unverified-risk.');

			return false;
		}

		return $io->confirm('I trust this publisher and accept the risks of installing an unmonitored plugin.', false);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function uploadArchive(string $archivePath, ?string $expectedSlug, ?string $siteHost): array
	{
		$envBaseUrl = getenv('INTERNAL_API_BASE_URL');
		if (!is_string($envBaseUrl) || '' === trim($envBaseUrl)) {
			$envBaseUrl = $_SERVER['INTERNAL_API_BASE_URL'] ?? $_ENV['INTERNAL_API_BASE_URL'] ?? null;
		}
		$baseUrl = rtrim(is_string($envBaseUrl) && '' !== trim($envBaseUrl) ? $envBaseUrl : 'http://127.0.0.1', '/');

		$envToken = getenv('INTERNAL_API_TOKEN');
		if (!is_string($envToken) || '' === trim($envToken)) {
			$envToken = $_SERVER['INTERNAL_API_TOKEN'] ?? $_ENV['INTERNAL_API_TOKEN'] ?? null;
		}
		if (!is_string($envToken) || '' === trim($envToken)) {
			throw new \RuntimeException('INTERNAL_API_TOKEN must be set to an administrator user API token before uploading plugin archives.');
		}

		$ch = curl_init($baseUrl.'/api/admin/plugins/external/upload');
		if (false === $ch) {
			throw new \RuntimeException('Could not initialize upload request.');
		}
		$headers = [
			'Accept: application/json',
			'X-AUTH-TOKEN: '.$envToken,
		];
		if (null !== $siteHost && '' !== $siteHost) {
			$headers[] = 'X-SITE-HOST: '.$siteHost;
		}
		$fields = ['archive' => new \CURLFile($archivePath, 'application/zip', basename($archivePath))];
		if (null !== $expectedSlug && '' !== $expectedSlug) {
			$fields['slug'] = $expectedSlug;
		}
		curl_setopt_array($ch, [
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $fields,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT => 120,
		]);
		$body = curl_exec($ch);
		$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$error = curl_error($ch);
		curl_close($ch);

		if (!is_string($body)) {
			throw new \RuntimeException('Archive upload failed: '.$error);
		}
		$decoded = json_decode($body, true);
		if ($status < 200 || $status >= 300 || !is_array($decoded)) {
			$msg = is_array($decoded) ? (string) ($decoded['message'] ?? $body) : $body;
			throw new \RuntimeException(sprintf('Archive upload returned HTTP %d: %s', $status, $msg));
		}

		return $decoded;
	}
}

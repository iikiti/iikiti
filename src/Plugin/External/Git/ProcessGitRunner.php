<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Git;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\External\Model\ExternalAuthType;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * Hardened `git` CLI wrapper using argv arrays, restricted protocols, disabled
 * hooks/symlinks/redirects, host-scoped HTTPS auth headers, and ephemeral 0600
 * SSH deploy key files with TOFU known_hosts read-back.
 */
final readonly class ProcessGitRunner implements GitRunnerInterface
{
	public function __construct(
		#[Autowire('%iikiti.plugin.git_timeout%')]
		private int $timeoutSeconds = 60,
		private string $gitBinary = 'git',
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
	) {
	}

	#[\Override]
	public function lsRemote(
		string $repoUrl,
		?string $httpOrigin,
		bool $heads,
		bool $tags,
		?string $pattern,
		?ExternalSourceCredentials $credentials,
		?string $sshKnownHosts,
		?string $resolvedIp = null,
		?string $expectedHost = null,
	): array {
		$args = [
			$this->gitBinary,
			'-c', 'core.hooksPath=/dev/null',
			'-c', 'core.symlinks=false',
			'-c', 'protocol.file.allow=never',
			'-c', 'protocol.ext.allow=never',
			'-c', 'http.followRedirects=false',
			'ls-remote',
		];
		if ($heads) {
			$args[] = '--heads';
		}
		if ($tags) {
			$args[] = '--tags';
			$args[] = '--refs';
		}
		$args[] = '--';
		$args[] = $repoUrl;
		if (null !== $pattern && '' !== trim($pattern)) {
			$args[] = trim($pattern);
		}

		$result = $this->execute($args, null, $httpOrigin, $credentials, $sshKnownHosts, $resolvedIp, $expectedHost);
		$refs = [];
		$lines = preg_split('/\r?\n/', trim($result['output']));
		foreach (is_array($lines) ? $lines : [] as $line) {
			$line = trim($line);
			if ('' === $line) {
				continue;
			}
			$parts = preg_split('/\s+/', $line, 2);
			if (is_array($parts) && 2 === count($parts) && 1 === preg_match('/^[0-9a-f]{40,64}$/i', $parts[0])) {
				$refs[$parts[1]] = strtolower($parts[0]);
			}
		}

		return [
			'refs' => $refs,
			'learnedKnownHosts' => $result['learnedKnownHosts'],
		];
	}

	#[\Override]
	public function shallowClone(
		string $repoUrl,
		?string $httpOrigin,
		string $ref,
		string $targetDir,
		?ExternalSourceCredentials $credentials,
		?string $sshKnownHosts,
		?string $resolvedIp = null,
		?string $expectedHost = null,
	): array {
		$cleanRef = trim($ref);
		if ('' === $cleanRef || str_starts_with($cleanRef, '-') || str_contains($cleanRef, '..') || 1 === preg_match('/[\x00-\x20\x7f]/', $cleanRef)) {
			throw new PluginException(sprintf('Invalid Git ref "%s".', $ref));
		}

		$shortBranch = preg_replace('#^refs/(?:heads|tags)/#', '', $cleanRef) ?? $cleanRef;
		$args = [
			$this->gitBinary,
			'-c', 'core.hooksPath=/dev/null',
			'-c', 'core.symlinks=false',
			'-c', 'protocol.file.allow=never',
			'-c', 'protocol.ext.allow=never',
			'-c', 'http.followRedirects=false',
			'clone',
			'--depth=1',
			'--single-branch',
			'--no-recurse-submodules',
			'--branch', $shortBranch,
			'--',
			$repoUrl,
			$targetDir,
		];

		$cloneResult = $this->execute($args, null, $httpOrigin, $credentials, $sshKnownHosts, $resolvedIp, $expectedHost);

		$revProcess = new Process(
			[$this->gitBinary, '-C', $targetDir, 'rev-parse', 'HEAD'],
			$targetDir,
			$this->baseEnv(),
			null,
			(float) $this->timeoutSeconds,
		);
		$revProcess->run();
		if (!$revProcess->isSuccessful()) {
			throw new PluginException('Could not determine checked-out Git commit SHA.');
		}

		return [
			'commitSha' => strtolower(trim($revProcess->getOutput())),
			'learnedKnownHosts' => $cloneResult['learnedKnownHosts'],
		];
	}

	/**
	 * @param list<string> $args
	 *
	 * @return array{output: string, learnedKnownHosts: ?string}
	 */
	private function execute(
		array $args,
		?string $cwd,
		?string $httpOrigin,
		?ExternalSourceCredentials $credentials,
		?string $sshKnownHosts,
		?string $resolvedIp = null,
		?string $expectedHost = null,
	): array {
		$env = $this->baseEnv();
		$tempDir = null;
		$keyFile = null;
		$knownHostsFile = null;
		$learnedKnownHosts = null;
		$usedAcceptNew = false;

		try {
			if (null !== $credentials && ExternalAuthType::HttpsToken === $credentials->authType && null !== $credentials->token && null !== $httpOrigin) {
				$username = null !== $credentials->username && '' !== trim($credentials->username) ? trim($credentials->username) : 'x-access-token';
				$basic = base64_encode($username.':'.$credentials->token);
				$env['GIT_CONFIG_COUNT'] = '1';
				$env['GIT_CONFIG_KEY_0'] = 'http.'.$httpOrigin.'.extraHeader';
				$env['GIT_CONFIG_VALUE_0'] = 'Authorization: Basic '.$basic;
			}

			if (null !== $credentials && ExternalAuthType::SshKey === $credentials->authType) {
				if (null !== $credentials->sshPassphrase && '' !== $credentials->sshPassphrase) {
					throw new PluginException('Passphrase-protected SSH deploy keys are not supported; use an unencrypted read-only deploy key.');
				}
			}

			if (null !== $credentials && ExternalAuthType::SshKey === $credentials->authType && null !== $credentials->sshPrivateKey) {
				$tempDir = sys_get_temp_dir().'/iikiti-git-ssh-'.bin2hex(random_bytes(8));
				if (!mkdir($tempDir, 0o700)) {
					$tempDir = null;
					throw new PluginException('Could not create temporary SSH directory.');
				}
				@chmod($tempDir, 0o700);

				$keyFile = $tempDir.'/id_key';
				if (!touch($keyFile) || !chmod($keyFile, 0o600)) {
					throw new PluginException('Could not secure temporary SSH deploy key file.');
				}
				$keyContent = rtrim($credentials->sshPrivateKey, "\r\n")."\n";
				if (false === file_put_contents($keyFile, $keyContent)) {
					throw new PluginException('Could not write temporary SSH deploy key.');
				}

				$knownHostsFile = $tempDir.'/known_hosts';
				if (null !== $sshKnownHosts && '' !== trim($sshKnownHosts)) {
					file_put_contents($knownHostsFile, rtrim($sshKnownHosts, "\r\n")."\n");
					$strictOpt = 'yes';
				} else {
					touch($knownHostsFile);
					$strictOpt = 'accept-new';
					$usedAcceptNew = true;
				}
				@chmod($knownHostsFile, 0o600);

				$pinOpts = '';
				if (null !== $resolvedIp && false !== filter_var($resolvedIp, FILTER_VALIDATE_IP) && null !== $expectedHost && '' !== trim($expectedHost)) {
					$pinOpts = sprintf(
						' -o Hostname=%s -o HostKeyAlias=%s',
						escapeshellarg($resolvedIp),
						escapeshellarg(strtolower(trim($expectedHost))),
					);
				}

				$env['GIT_SSH_COMMAND'] = sprintf(
					'ssh -F /dev/null -i %s -o IdentitiesOnly=yes -o BatchMode=yes -o ForwardAgent=no -o ClearAllForwardings=yes -o ForwardX11=no -o StrictHostKeyChecking=%s -o UserKnownHostsFile=%s%s',
					escapeshellarg($keyFile),
					$strictOpt,
					escapeshellarg($knownHostsFile),
					$pinOpts,
				);
			}

			$process = new Process($args, $cwd, $env, null, (float) $this->timeoutSeconds);
			$process->run();

			if ($usedAcceptNew && is_file($knownHostsFile)) {
				$contents = file_get_contents($knownHostsFile);
				if (false !== $contents && '' !== trim($contents)) {
					$learnedKnownHosts = trim($contents);
				}
			}

			if (!$process->isSuccessful()) {
				$stderr = trim($process->getErrorOutput());
				if (null !== $credentials) {
					$stderr = $credentials->scrub($stderr);
				}
				throw new PluginException(sprintf('Git command failed: %s', '' !== $stderr ? $stderr : 'unknown error'));
			}

			return [
				'output' => $process->getOutput(),
				'learnedKnownHosts' => $learnedKnownHosts,
			];
		} finally {
			if (null !== $keyFile && is_file($keyFile)) {
				$size = filesize($keyFile);
				if (is_int($size) && $size > 0) {
					@file_put_contents($keyFile, str_repeat("\0", $size));
				}
				@unlink($keyFile);
			}
			if (null !== $knownHostsFile && is_file($knownHostsFile)) {
				@unlink($knownHostsFile);
			}
			if (null !== $tempDir && is_dir($tempDir)) {
				@rmdir($tempDir);
			}
		}
	}

	/**
	 * @return array<string, string|false>
	 */
	private function baseEnv(): array
	{
		$isProd = in_array(strtolower($this->environment), ['prod', 'production'], true);

		return [
			'GIT_TERMINAL_PROMPT' => '0',
			'GIT_CONFIG_NOSYSTEM' => '1',
			'GIT_CONFIG_GLOBAL' => '/dev/null',
			'GIT_ALLOW_PROTOCOL' => $isProd ? 'https:ssh' : 'https:http:ssh',
			'GIT_LFS_SKIP_SMUDGE' => '1',
			// Clear inherited Git/SSH/askpass variables to prevent host key/agent/config leakage.
			'GIT_SSH' => false,
			'GIT_SSH_COMMAND' => false,
			'SSH_AUTH_SOCK' => false,
			'GIT_ASKPASS' => false,
			'SSH_ASKPASS' => false,
			'GIT_CONFIG_PARAMETERS' => false,
			'GIT_CONFIG_COUNT' => false,
		];
	}
}

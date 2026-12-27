<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\External;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\External\Git\ProcessGitRunner;
use iikiti\CMS\Plugin\External\Model\ExternalAuthType;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use PHPUnit\Framework\TestCase;

final class ProcessGitRunnerTest extends TestCase
{
	private string $tempDir;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti-git-runner-test-'.bin2hex(random_bytes(6));
		mkdir($this->tempDir, 0o700, true);
	}

	protected function tearDown(): void
	{
		if (!is_dir($this->tempDir)) {
			return;
		}
		foreach (glob($this->tempDir.'/*') ?: [] as $file) {
			@unlink($file);
		}
		@rmdir($this->tempDir);
	}

	public function testParsesLsRemoteAndSendsHostScopedAuthAndClearedEnv(): void
	{
		$envDump = $this->tempDir.'/env.json';
		$fakeGit = $this->tempDir.'/fake-git';
		file_put_contents($fakeGit, <<<PHP
			#!/usr/bin/env php
			<?php
			file_put_contents('{$envDump}', json_encode([
				'argv' => \$argv,
				'GIT_CONFIG_COUNT' => getenv('GIT_CONFIG_COUNT'),
				'GIT_CONFIG_KEY_0' => getenv('GIT_CONFIG_KEY_0'),
				'GIT_CONFIG_VALUE_0' => getenv('GIT_CONFIG_VALUE_0'),
				'GIT_ALLOW_PROTOCOL' => getenv('GIT_ALLOW_PROTOCOL'),
				'SSH_AUTH_SOCK' => getenv('SSH_AUTH_SOCK'),
				'GIT_SSH_COMMAND' => getenv('GIT_SSH_COMMAND'),
			]));
			echo "1111111111111111111111111111111111111111\trefs/tags/v1.0.0\n";
			echo "malformed-line\n";
			echo str_repeat('a', 64)."\trefs/tags/v2.0.0\n";
			PHP);
		chmod($fakeGit, 0o755);

		$runner = new ProcessGitRunner(timeoutSeconds: 10, gitBinary: $fakeGit, environment: 'prod');
		$creds = new ExternalSourceCredentials(ExternalAuthType::HttpsToken, token: 'tok_secret_123', username: 'bot');
		$result = $runner->lsRemote('https://github.com/acme/repo.git', 'https://github.com', false, true, null, $creds, null);

		self::assertSame([
			'refs/tags/v1.0.0' => '1111111111111111111111111111111111111111',
			'refs/tags/v2.0.0' => str_repeat('a', 64),
		], $result['refs']);

		$captured = json_decode((string) file_get_contents($envDump), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('http.https://github.com.extraHeader', $captured['GIT_CONFIG_KEY_0']);
		self::assertSame('Authorization: Basic '.base64_encode('bot:tok_secret_123'), $captured['GIT_CONFIG_VALUE_0']);
		self::assertSame('https:ssh', $captured['GIT_ALLOW_PROTOCOL']);
		self::assertFalse($captured['SSH_AUTH_SOCK']);
		self::assertContains('http.followRedirects=false', $captured['argv']);
		self::assertContains('core.hooksPath=/dev/null', $captured['argv']);
		self::assertContains('core.symlinks=false', $captured['argv']);
	}

	public function testScrubsTokensAndSshKeyFromStderrOnFailure(): void
	{
		$token = 'ghp_very_secret_token_987';
		$fakeGit = $this->tempDir.'/fake-git-fail';
		$basic = base64_encode('x-access-token:'.$token);
		file_put_contents($fakeGit, <<<PHP
			#!/usr/bin/env php
			<?php
			fwrite(STDERR, "fatal: auth failed for {$token} and {$basic}\n");
			exit(128);
			PHP);
		chmod($fakeGit, 0o755);

		$runner = new ProcessGitRunner(timeoutSeconds: 10, gitBinary: $fakeGit, environment: 'prod');
		$creds = new ExternalSourceCredentials(ExternalAuthType::HttpsToken, token: $token);

		try {
			$runner->lsRemote('https://github.com/acme/repo.git', 'https://github.com', false, true, null, $creds, null);
			self::fail('Expected PluginException on git failure.');
		} catch (PluginException $exception) {
			self::assertStringNotContainsString($token, $exception->getMessage());
			self::assertStringNotContainsString($basic, $exception->getMessage());
			self::assertStringContainsString('[REDACTED]', $exception->getMessage());
		}
	}

	public function testSshTofuReadsBackKnownHostsAndCleansUpKeyFile(): void
	{
		$keyPathDump = $this->tempDir.'/keypath.txt';
		$fakeGit = $this->tempDir.'/fake-git-ssh';
		file_put_contents($fakeGit, <<<PHP
			#!/usr/bin/env php
			<?php
			\$cmd = (string) getenv('GIT_SSH_COMMAND');
			if (preg_match("/-i '([^']+)'/", \$cmd, \$m)) {
				\$perms = substr(sprintf('%o', fileperms(\$m[1])), -4);
				file_put_contents('{$keyPathDump}', \$m[1]."\n".\$perms."\n".\$cmd);
			}
			if (preg_match("/UserKnownHostsFile='([^']+)'/", \$cmd, \$kh)) {
				file_put_contents(\$kh[1], "github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA\n");
			}
			echo "1111111111111111111111111111111111111111\trefs/heads/main\n";
			PHP);
		chmod($fakeGit, 0o755);

		$runner = new ProcessGitRunner(timeoutSeconds: 10, gitBinary: $fakeGit, environment: 'prod');
		$creds = new ExternalSourceCredentials(ExternalAuthType::SshKey, sshPrivateKey: "-----BEGIN OPENSSH PRIVATE KEY-----\ntest\n-----END OPENSSH PRIVATE KEY-----");
		$result = $runner->lsRemote('ssh://git@github.com/acme/repo.git', null, true, false, null, $creds, null);

		self::assertSame('github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA', $result['learnedKnownHosts']);
		$lines = explode("\n", (string) file_get_contents($keyPathDump), 3);
		self::assertSame('0600', $lines[1]);
		self::assertStringContainsString('StrictHostKeyChecking=accept-new', $lines[2]);
		self::assertStringContainsString('-F /dev/null', $lines[2]);
		self::assertFileDoesNotExist($lines[0]);
	}

	public function testRejectsPassphraseProtectedSshKeyAndUnsafeRefs(): void
	{
		$runner = new ProcessGitRunner(timeoutSeconds: 5, gitBinary: 'git', environment: 'prod');

		try {
			$runner->shallowClone('https://github.com/acme/repo.git', 'https://github.com', '--upload-pack=id', $this->tempDir.'/out', null, null);
			self::fail('Expected PluginException for unsafe ref.');
		} catch (PluginException) {
			$this->addToAssertionCount(1);
		}

		$creds = new ExternalSourceCredentials(ExternalAuthType::SshKey, sshPrivateKey: 'key', sshPassphrase: 'secret');
		$this->expectException(PluginException::class);
		$runner->lsRemote('ssh://git@github.com/acme/repo.git', null, true, false, null, $creds, null);
	}
}

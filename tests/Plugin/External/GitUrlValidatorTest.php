<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\External;

use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\External\Git\GitUrlValidator;
use iikiti\CMS\Plugin\External\Model\ExternalGitHostType;
use PHPUnit\Framework\TestCase;

final class GitUrlValidatorTest extends TestCase
{
	public function testAcceptsHttpsGitHubAndDetectsHostType(): void
	{
		$validator = new GitUrlValidator('prod', ['github.com'], allowPrivateNetwork: true);
		$parsed = $validator->validateAndParse('https://github.com/acme/my-plugin.git');

		self::assertSame('https://github.com/acme/my-plugin.git', $parsed['url']);
		self::assertSame('github.com', $parsed['host']);
		self::assertSame('acme/my-plugin', $parsed['repoPath']);
		self::assertSame(ExternalGitHostType::GitHub, $parsed['hostType']);
		self::assertFalse($parsed['isSsh']);
	}

	public function testNormalizesScpStyleSshUrl(): void
	{
		$validator = new GitUrlValidator('prod', ['gitlab.com'], allowPrivateNetwork: true);
		$parsed = $validator->validateAndParse('git@gitlab.com:acme/group/my-plugin.git');

		self::assertSame('ssh://git@gitlab.com/acme/group/my-plugin.git', $parsed['url']);
		self::assertSame(ExternalGitHostType::GitLab, $parsed['hostType']);
		self::assertTrue($parsed['isSsh']);
	}

	public function testRejectsArgumentInjection(): void
	{
		$validator = new GitUrlValidator('prod', [], allowPrivateNetwork: true);
		$this->expectException(SecurityViolationException::class);
		$validator->validateAndParse('--upload-pack=id');
	}

	public function testRejectsDisallowedSchemesAndEmbeddedCredentials(): void
	{
		$validator = new GitUrlValidator('prod', [], allowPrivateNetwork: true);

		foreach ([
			'file:///etc/passwd',
			'ext::sh -c id',
			'git://github.com/acme/repo.git',
			'https://user:secret@github.com/acme/repo.git',
			'http://github.com/acme/repo.git',
			'https://github.com/acme/%2e%2e/secret.git',
			'ssh://-oProxyCommand=id@github.com/acme/repo.git',
			'ssh://git@-badhost/acme/repo.git',
		] as $badUrl) {
			try {
				$validator->validateAndParse($badUrl);
				self::fail(sprintf('Expected SecurityViolationException for URL "%s".', $badUrl));
			} catch (SecurityViolationException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testRejectsPrivateIpsAndLocalhost(): void
	{
		$validator = new GitUrlValidator('prod', [], allowPrivateNetwork: false);

		foreach ([
			'https://127.0.0.1/acme/repo.git',
			'https://10.0.0.5/acme/repo.git',
			'https://100.64.0.1/acme/repo.git',
			'https://169.254.169.254/latest/meta-data',
			'https://localhost/acme/repo.git',
			'https://[::1]/acme/repo.git',
		] as $badUrl) {
			try {
				$validator->validateAndParse($badUrl);
				self::fail(sprintf('Expected SecurityViolationException for URL "%s".', $badUrl));
			} catch (SecurityViolationException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testEnforcesAllowedGitHosts(): void
	{
		$validator = new GitUrlValidator('prod', ['github.com'], allowPrivateNetwork: true);
		self::assertSame('github.com', $validator->validateAndParse('https://github.com/acme/repo.git')['host']);

		$this->expectException(SecurityViolationException::class);
		$validator->validateAndParse('https://gitlab.com/acme/repo.git');
	}

	public function testValidatesSubpathAgainstTraversal(): void
	{
		$validator = new GitUrlValidator('prod', [], allowPrivateNetwork: true);
		self::assertSame('packages/my-plugin', $validator->validateSubpath('packages/my-plugin/'));
		self::assertNull($validator->validateSubpath('  '));

		foreach (['../secret', '/etc/passwd', 'a/../../b', 'C:/Windows'] as $badSubpath) {
			try {
				$validator->validateSubpath($badSubpath);
				self::fail(sprintf('Expected SecurityViolationException for subpath "%s".', $badSubpath));
			} catch (SecurityViolationException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}

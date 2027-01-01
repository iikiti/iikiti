<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Git;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;

interface GitRunnerInterface
{
	/**
	 * List remote heads or tags via `git ls-remote`.
	 *
	 * @return array{refs: array<string, string>, learnedKnownHosts: ?string} map of full ref name => commit SHA
	 *
	 * @throws PluginException
	 */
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
	): array;

	/**
	 * Perform a shallow single-branch checkout into `$targetDir`.
	 *
	 * @return array{commitSha: string, learnedKnownHosts: ?string}
	 *
	 * @throws PluginException
	 */
	public function shallowClone(
		string $repoUrl,
		?string $httpOrigin,
		string $ref,
		string $targetDir,
		?ExternalSourceCredentials $credentials,
		?string $sshKnownHosts,
		?string $resolvedIp = null,
		?string $expectedHost = null,
	): array;
}

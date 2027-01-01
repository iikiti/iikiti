<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Git;

use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\External\Model\ExternalGitHostType;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Validates and normalizes external Git repository URLs and monorepo subpaths,
 * defending against argument injection, disallowed schemes, embedded
 * credentials, host allow-list bypasses, and private-network SSRF targets.
 */
final class GitUrlValidator
{
	/**
	 * @param list<string> $allowedGitHosts
	 */
	public function __construct(
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
		#[Autowire('%iikiti.plugin.allowed_git_hosts%')]
		private readonly array $allowedGitHosts = [],
		private readonly bool $allowPrivateNetwork = false,
	) {
	}

	/**
	 * @return array{url: string, scheme: string, host: string, port: ?int, path: string, repoPath: string, hostType: ExternalGitHostType, isSsh: bool, resolvedIp: ?string}
	 */
	public function validateAndParse(string $rawUrl): array
	{
		$url = trim($rawUrl);
		if ('' === $url) {
			throw new SecurityViolationException('Git repository URL cannot be empty.');
		}
		if (str_starts_with($url, '-')) {
			throw new SecurityViolationException('Git repository URL cannot start with "-".');
		}
		if (1 === preg_match('/[\x00-\x20\x7f]/', $url)) {
			throw new SecurityViolationException('Git repository URL contains disallowed whitespace or control characters.');
		}

		// Convert SCP-like SSH syntax (git@github.com:org/repo.git) to ssh:// form.
		if (1 === preg_match('/^([A-Za-z0-9][A-Za-z0-9._-]*)@([A-Za-z0-9][A-Za-z0-9.-]*):([^\/].*)$/', $url, $scpMatch)) {
			$user = $scpMatch[1];
			$host = strtolower($scpMatch[2]);
			$path = '/'.ltrim($scpMatch[3], '/');
			$url = 'ssh://'.$user.'@'.$host.$path;
		}

		if (str_starts_with(strtolower($url), 'ssh://')) {
			return $this->parseSshUrl($url);
		}

		$isProd = in_array(strtolower($this->environment), ['prod', 'production'], true);
		$allowedSchemes = $isProd ? ['https'] : ['https', 'http'];
		$parsed = UriHelper::parseAbsoluteAuthorityUrl(
			$url,
			$allowedSchemes,
			allowCredentials: false,
			allowQuery: false,
			allowFragment: false,
		);
		if (null === $parsed) {
			throw new SecurityViolationException(sprintf('Git repository URL "%s" is not allowed. Use HTTPS (or SSH for deploy keys) without embedded credentials.', $rawUrl));
		}

		$host = strtolower((string) $parsed->getAsciiHost());
		$path = $parsed->getPath();
		if ('' === $host || '' === $path || '/' === $path) {
			throw new SecurityViolationException(sprintf('Git repository URL "%s" must include a valid repository path.', $rawUrl));
		}
		if (str_contains($rawUrl, '%')) {
			throw new SecurityViolationException(sprintf('Git repository URL "%s" must not contain percent-encoded characters.', $rawUrl));
		}
		$this->assertSafeRepoPath($path, $rawUrl);

		$this->assertHostAllowed($host);
		$resolvedIp = $this->assertPublicHost($host);

		$scheme = strtolower($parsed->getScheme());
		$port = $parsed->getPort();
		$normalizedUrl = $scheme.'://'.$host.(null !== $port ? ':'.$port : '').$path;

		return [
			'url' => $normalizedUrl,
			'scheme' => $scheme,
			'host' => $host,
			'port' => $port,
			'path' => $path,
			'repoPath' => $this->normalizeRepoPath($path),
			'hostType' => $this->detectHostType($host),
			'isSsh' => false,
			'resolvedIp' => $resolvedIp,
		];
	}

	/**
	 * @return array{url: string, scheme: string, host: string, port: ?int, path: string, repoPath: string, hostType: ExternalGitHostType, isSsh: bool, resolvedIp: ?string}
	 */
	private function parseSshUrl(string $url): array
	{
		if (1 !== preg_match('#^ssh://([A-Za-z0-9][A-Za-z0-9._-]*)@([A-Za-z0-9][A-Za-z0-9.-]*)(?::(\d{1,5}))?(/[A-Za-z0-9._/-]+)$#D', $url, $matches)) {
			throw new SecurityViolationException(sprintf('SSH Git URL "%s" is invalid.', $url));
		}

		$host = strtolower($matches[2]);
		$port = '' !== $matches[3] ? (int) $matches[3] : null;
		$path = $matches[4];

		if (null !== $port && ($port < 1 || $port > 65535)) {
			throw new SecurityViolationException(sprintf('SSH Git URL "%s" specifies an invalid port.', $url));
		}
		if (str_contains($path, '//') || '/' === $path) {
			throw new SecurityViolationException(sprintf('SSH Git URL "%s" contains an invalid repository path.', $url));
		}
		$this->assertSafeRepoPath($path, $url);

		$this->assertHostAllowed($host);
		$resolvedIp = $this->assertPublicHost($host);

		return [
			'url' => $url,
			'scheme' => 'ssh',
			'host' => $host,
			'port' => $port,
			'path' => $path,
			'repoPath' => $this->normalizeRepoPath($path),
			'hostType' => $this->detectHostType($host),
			'isSsh' => true,
			'resolvedIp' => $resolvedIp,
		];
	}

	private function assertSafeRepoPath(string $path, string $rawUrl): void
	{
		if (str_contains($path, '%')) {
			throw new SecurityViolationException(sprintf('Git repository URL "%s" must not contain percent-encoded characters in the path.', $rawUrl));
		}
		$segments = explode('/', trim($path, '/'));
		foreach ($segments as $segment) {
			if ('' === $segment || '.' === $segment || '..' === $segment || 1 !== preg_match('/^[A-Za-z0-9._-]+$/D', $segment)) {
				throw new SecurityViolationException(sprintf('Git repository URL "%s" contains an invalid path segment.', $rawUrl));
			}
		}
	}

	public function validateSubpath(?string $subpath): ?string
	{
		if (null === $subpath) {
			return null;
		}
		$trimmed = trim($subpath);
		if ('' === $trimmed) {
			return null;
		}
		$normalized = str_replace('\\', '/', $trimmed);
		$normalized = trim($normalized, '/');
		if (str_starts_with($trimmed, '/') || str_starts_with($trimmed, '\\') || 1 === preg_match('/^[A-Za-z]:/', $normalized)) {
			throw new SecurityViolationException('Git repository subpath must be relative.');
		}
		if (str_contains($normalized, '..') || 1 === preg_match('/[\x00-\x1f\x7f]/', $normalized)) {
			throw new SecurityViolationException('Git repository subpath contains disallowed path traversal or control characters.');
		}
		if (1 !== preg_match('#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#D', $normalized)) {
			throw new SecurityViolationException(sprintf('Git repository subpath "%s" contains invalid characters.', $subpath));
		}

		return $normalized;
	}

	public function detectHostType(string $host): ExternalGitHostType
	{
		$host = strtolower($host);
		if ('github.com' === $host || str_ends_with($host, '.github.com')) {
			return ExternalGitHostType::GitHub;
		}
		if ('gitlab.com' === $host || str_contains($host, 'gitlab')) {
			return ExternalGitHostType::GitLab;
		}
		if ('bitbucket.org' === $host || str_contains($host, 'bitbucket')) {
			return ExternalGitHostType::Bitbucket;
		}
		if (str_contains($host, 'gitea') || str_contains($host, 'forgejo') || 'codeberg.org' === $host) {
			return ExternalGitHostType::Gitea;
		}

		return ExternalGitHostType::Generic;
	}

	/**
	 * Build the origin prefix used for host-scoped `http.<origin>.extraHeader`.
	 *
	 * @param array{scheme: string, host: string, port: ?int} $parsed
	 */
	public function buildHttpOrigin(array $parsed): string
	{
		return $parsed['scheme'].'://'.$parsed['host'].(null !== $parsed['port'] ? ':'.$parsed['port'] : '');
	}

	private function normalizeRepoPath(string $path): string
	{
		$clean = trim($path, '/');
		if (str_ends_with(strtolower($clean), '.git')) {
			$clean = substr($clean, 0, -4);
		}

		return trim($clean, '/');
	}

	private function assertHostAllowed(string $host): void
	{
		$allowed = [];
		foreach ($this->allowedGitHosts as $entry) {
			$normalized = strtolower(trim($entry));
			if ('' !== $normalized) {
				$allowed[] = $normalized;
			}
		}
		if ([] === $allowed) {
			$isProd = in_array(strtolower($this->environment), ['prod', 'production'], true);
			if ($isProd) {
				throw new SecurityViolationException('PLUGIN_ALLOWED_GIT_HOSTS must be configured in production when external Git sources are enabled.');
			}

			return;
		}

		if (!in_array($host, $allowed, true)) {
			throw new SecurityViolationException(sprintf('Git host "%s" is not in PLUGIN_ALLOWED_GIT_HOSTS.', $host));
		}
	}

	private function assertPublicHost(string $host): ?string
	{
		if ($this->allowPrivateNetwork) {
			return null;
		}

		if ('localhost' === $host || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
			throw new SecurityViolationException(sprintf('Git host "%s" resolves to a disallowed private/local domain.', $host));
		}

		// If the host is already an IP literal, validate it directly.
		$trimmedIp = trim($host, '[]');
		if (false !== filter_var($trimmedIp, FILTER_VALIDATE_IP)) {
			$this->assertPublicIp($trimmedIp, $host);

			return $trimmedIp;
		}

		$ips = [];
		$recordsV4 = @gethostbynamel($host);
		if (is_array($recordsV4)) {
			$ips = array_merge($ips, $recordsV4);
		}
		if (function_exists('dns_get_record')) {
			$recordsV6 = @dns_get_record($host, DNS_AAAA);
			if (is_array($recordsV6)) {
				foreach ($recordsV6 as $record) {
					if (isset($record['ipv6']) && is_string($record['ipv6'])) {
						$ips[] = $record['ipv6'];
					}
				}
			}
		}

		if ([] === $ips) {
			throw new SecurityViolationException(sprintf('Git host "%s" could not be resolved.', $host));
		}

		foreach ($ips as $ip) {
			$this->assertPublicIp($ip, $host);
		}

		return $ips[0];
	}

	private function assertPublicIp(string $ip, string $host): void
	{
		if (
			false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ||
			IpUtils::isPrivateIp($ip) ||
			IpUtils::checkIp($ip, ['100.64.0.0/10', '0.0.0.0/8'])
		) {
			throw new SecurityViolationException(sprintf('Git host "%s" resolves to a disallowed private or reserved IP address.', $host));
		}
	}
}

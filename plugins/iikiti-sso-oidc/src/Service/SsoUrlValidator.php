<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Service;

/**
 * Validates outbound IdP discovery/JWKS/token/SSO URLs against SSRF while allowing
 * explicitly configured enterprise intranet hosts (`IIKITI_SSO_INTERNAL_HOSTS`
 * or `IIKITI_SSO_ALLOW_PRIVATE_NETWORKS=1`).
 */
final class SsoUrlValidator
{
	public function assertSafeUrl(string $url): void
	{
		$parts = parse_url($url);
		if (!\is_array($parts)) {
			throw new \InvalidArgumentException('Invalid SSO endpoint URL.');
		}

		$scheme = strtolower($parts['scheme'] ?? '');
		$rawHost = strtolower($parts['host'] ?? '');
		$host = trim($rawHost, '[]');
		if ('' === $host) {
			throw new \InvalidArgumentException('SSO endpoint URL must include a host.');
		}

		$appEnv = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? 'prod';
		if ('https' !== $scheme && !('http' === $scheme && \in_array($appEnv, ['dev', 'test'], true))) {
			throw new \InvalidArgumentException('SSO endpoint URL must use HTTPS.');
		}

		if ($this->isExplicitlyAllowedInternalHost($host)) {
			return;
		}

		$ips = $this->resolveIps($host);
		if ([] === $ips) {
			throw new \InvalidArgumentException(sprintf('SSO endpoint host "%s" could not be resolved.', $host));
		}

		$allowPrivate = '1' === ($_ENV['IIKITI_SSO_ALLOW_PRIVATE_NETWORKS'] ?? $_SERVER['IIKITI_SSO_ALLOW_PRIVATE_NETWORKS'] ?? '0');

		foreach ($ips as $ip) {
			$this->assertAllowedIp($ip, $host, $allowPrivate);
		}
	}

	/**
	 * @return list<string>
	 */
	private function resolveIps(string $host): array
	{
		if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
			return [$host];
		}

		$ips = [];
		$records = @dns_get_record($host, DNS_A | DNS_AAAA);
		if (\is_array($records)) {
			foreach ($records as $record) {
				if (\is_string($record['ip'] ?? null)) {
					$ips[] = $record['ip'];
				}
				if (\is_string($record['ipv6'] ?? null)) {
					$ips[] = $record['ipv6'];
				}
			}
		}

		if ([] === $ips) {
			$v4 = @gethostbynamel($host);
			if (\is_array($v4)) {
				$ips = $v4;
			}
		}

		return array_values(array_unique($ips));
	}

	private function assertAllowedIp(string $ip, string $host, bool $allowPrivate): void
	{
		$normalized = strtolower($ip);
		// Unwrap IPv4-mapped IPv6 addresses (e.g. ::ffff:169.254.169.254 or ::ffff:127.0.0.1).
		if (str_starts_with($normalized, '::ffff:')) {
			$mapped = substr($normalized, 7);
			if (false !== filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
				$normalized = $mapped;
			}
		}

		// Always block cloud metadata & link-local addresses (169.254.0.0/16, fe80::/10).
		if (str_starts_with($normalized, '169.254.') || str_starts_with($normalized, 'fe80:') || '::1' === $normalized || str_starts_with($normalized, '127.')) {
			throw new \InvalidArgumentException('SSO endpoint URL cannot target loopback, link-local, or metadata addresses.');
		}

		$flags = $allowPrivate
			? FILTER_FLAG_NO_RES_RANGE
			: (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);

		if (false === filter_var($normalized, FILTER_VALIDATE_IP, $flags)) {
			throw new \InvalidArgumentException(sprintf('SSO endpoint host "%s" resolves to a disallowed private/reserved IP address.', $host));
		}
	}

	private function isExplicitlyAllowedInternalHost(string $host): bool
	{
		$raw = $_ENV['IIKITI_SSO_INTERNAL_HOSTS'] ?? $_SERVER['IIKITI_SSO_INTERNAL_HOSTS'] ?? '';
		if (!\is_string($raw) || '' === trim($raw)) {
			return false;
		}

		foreach (explode(',', $raw) as $entry) {
			if (strtolower(trim($entry)) === $host) {
				return true;
			}
		}

		return false;
	}
}

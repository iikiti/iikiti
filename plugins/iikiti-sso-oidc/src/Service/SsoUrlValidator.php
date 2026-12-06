<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Service;

use iikiti\CMS\Url\UriHelper;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Validates outbound IdP discovery/JWKS/token/SSO URLs against SSRF while allowing
 * explicitly configured enterprise intranet hosts (`IIKITI_SSO_INTERNAL_HOSTS`
 * or `IIKITI_SSO_ALLOW_PRIVATE_NETWORKS=1`).
 */
final class SsoUrlValidator
{
	#[\NoDiscard]
	public function assertSafeUrl(string $url): string
	{
		$appEnv = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? 'prod';
		$allowedSchemes = \in_array($appEnv, ['dev', 'test'], true) ? ['https', 'http'] : ['https'];
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, $allowedSchemes, allowCredentials: false, allowFragment: false);
		if (null === $parsed) {
			throw new \InvalidArgumentException('Invalid SSO endpoint URL (must use HTTPS without embedded credentials or fragment).');
		}

		$canonical = $parsed->toAsciiString();
		$host = UriHelper::extractNormalizedHost($canonical, stripIpv6Brackets: true, stripTrailingDot: true) ?? '';
		if ('' === $host) {
			throw new \InvalidArgumentException('SSO endpoint URL must include a host.');
		}

		if ($this->isExplicitlyAllowedInternalHost($host)) {
			return $canonical;
		}

		$ips = $this->resolveIps($host);
		if ([] === $ips) {
			throw new \InvalidArgumentException(sprintf('SSO endpoint host "%s" could not be resolved.', $host));
		}

		$allowPrivate = '1' === ($_ENV['IIKITI_SSO_ALLOW_PRIVATE_NETWORKS'] ?? $_SERVER['IIKITI_SSO_ALLOW_PRIVATE_NETWORKS'] ?? '0');

		foreach ($ips as $ip) {
			$this->assertAllowedIp($ip, $host, $allowPrivate);
		}

		return $canonical;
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
		$normalized = strtolower(trim($ip, '[]'));
		// Unwrap IPv4-mapped IPv6 addresses (both dotted ::ffff:169.254.169.254 and WHATWG hex ::ffff:a9fe:a9fe).
		$packed = @inet_pton($normalized);
		if (\is_string($packed) && 16 === \strlen($packed) && "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" === substr($packed, 0, 12)) {
			$unwrapped = @inet_ntop(substr($packed, 12, 4));
			if (\is_string($unwrapped)) {
				$normalized = $unwrapped;
			}
		}

		// Always block cloud metadata, link-local, and loopback ranges.
		if (IpUtils::checkIp($normalized, ['169.254.0.0/16', '127.0.0.0/8', 'fe80::/10', '::1/128', '::ffff:169.254.0.0/112', '::ffff:127.0.0.0/104'])) {
			throw new \InvalidArgumentException('SSO endpoint URL cannot target loopback, link-local, or metadata addresses.');
		}

		if (!$allowPrivate && IpUtils::checkIp($normalized, IpUtils::PRIVATE_SUBNETS)) {
			throw new \InvalidArgumentException(sprintf('SSO endpoint host "%s" resolves to a disallowed private/reserved IP address.', $host));
		}

		$flags = $allowPrivate ?
			FILTER_FLAG_NO_RES_RANGE :
			(FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);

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

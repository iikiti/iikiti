<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

use iikiti\CMS\Url\UriHelper;

/**
 * Plugin-local SSRF validator for remote importer endpoints (Drupal JSON:API)
 * and opt-in remote media downloads.
 *
 * Enforces HTTPS in prod (allows http in non-prod only when explicitly permitted),
 * rejects credentials, fragments, non-standard ports, localhost/internal hosts,
 * private/reserved IP literals, IPv4-mapped IPv6 addresses, and CGNAT (100.64.0.0/10).
 * Always pair with Symfony's NoPrivateNetworkHttpClient and `max_redirects: 0`.
 */
final readonly class ImportUrlValidator
{
	public function __construct(
		private bool $requireHttps = true,
	) {
	}

	#[\NoDiscard]
	public function assertValid(string $url, bool $allowFragment = false): string
	{
		$trimmed = trim($url);
		if ('' === $trimmed || strlen($trimmed) > 2048) {
			throw new \InvalidArgumentException('Remote import URL must be a non-empty URL up to 2048 bytes.');
		}

		$schemes = $this->requireHttps ? ['https'] : ['https', 'http'];
		$parsed = UriHelper::parseAbsoluteAuthorityUrl(
			$trimmed,
			$schemes,
			allowCredentials: false,
			allowFragment: $allowFragment,
			maxLength: 2048,
		);
		if (null === $parsed) {
			$schemeLabel = $this->requireHttps ? 'HTTPS' : 'HTTP(S)';
			throw new \InvalidArgumentException(sprintf('Remote import URL must be a valid credential-free %s URL.', $schemeLabel));
		}

		$port = $parsed->getPort();
		$allowedPorts = $this->requireHttps ? [443] : [80, 443];
		if (null !== $port && !in_array($port, $allowedPorts, true)) {
			throw new \InvalidArgumentException('Remote import URL must use a standard port.');
		}

		$host = UriHelper::extractNormalizedHost($parsed->toAsciiString(), stripIpv6Brackets: true, stripTrailingDot: true) ?? '';
		if (
			'' === $host ||
			'localhost' === $host ||
			str_ends_with($host, '.localhost') ||
			str_ends_with($host, '.local') ||
			str_ends_with($host, '.internal')
		) {
			throw new \InvalidArgumentException('Remote import URL host is not a public host.');
		}

		if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
			if (false === filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
				throw new \InvalidArgumentException('Remote import URL must not target private or reserved IP ranges.');
			}
			// Reject IPv4-mapped IPv6 literals and CGNAT (100.64.0.0/10).
			$packed = @inet_pton($host);
			if (is_string($packed) && 16 === strlen($packed) && str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")) {
				throw new \InvalidArgumentException('Remote import URL must not target IPv4-mapped IPv6 addresses.');
			}
			$ipLong = ip2long($host);
			if (false !== $ipLong && ($ipLong & 0xFFC00000) === 0x64400000) {
				throw new \InvalidArgumentException('Remote import URL must not target CGNAT IP ranges.');
			}
		}

		return $parsed->toAsciiString();
	}
}

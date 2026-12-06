<?php

declare(strict_types=1);

namespace iikiti\CMS\Webhook;

use iikiti\CMS\Url\UriHelper;

/**
 * Validates outbound webhook URLs against SSRF (HTTPS only, no credentials,
 * standard port, and no loopback/private/reserved IP literals or localhost).
 */
final readonly class PublicHttpUrlValidator
{
	#[\NoDiscard]
	public function assertValid(string $url): string
	{
		$trimmed = trim($url);
		if ('' === $trimmed || strlen($trimmed) > 2048) {
			throw new \InvalidArgumentException('Webhook URL must be a non-empty HTTPS URL.');
		}

		$parsed = UriHelper::parseAbsoluteAuthorityUrl($trimmed, ['https'], allowCredentials: false, allowFragment: false, maxLength: 2048);
		if (null === $parsed) {
			throw new \InvalidArgumentException('Webhook URL must be a valid credential-free HTTPS URL.');
		}
		$port = $parsed->getPort();
		if (null !== $port && 443 !== $port) {
			throw new \InvalidArgumentException('Webhook URL must use standard HTTPS port 443.');
		}

		$host = UriHelper::extractNormalizedHost($parsed->toAsciiString(), stripIpv6Brackets: true, stripTrailingDot: true) ?? '';
		if ('' === $host || 'localhost' === $host || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
			throw new \InvalidArgumentException('Webhook URL host is not a public host.');
		}

		if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
			if (false === filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
				throw new \InvalidArgumentException('Webhook URL must not target private or reserved IP ranges.');
			}
			// Reject IPv4-mapped IPv6 literals via 16-byte inet_pton() comparison and CGNAT (100.64.0.0/10).
			$packed = @inet_pton($host);
			if (is_string($packed) && 16 === strlen($packed) && str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")) {
				throw new \InvalidArgumentException('Webhook URL must not target IPv4-mapped IPv6 addresses.');
			}
			$ipLong = ip2long($host);
			if (false !== $ipLong && ($ipLong & 0xFFC00000) === 0x64400000) {
				throw new \InvalidArgumentException('Webhook URL must not target CGNAT IP ranges.');
			}
		}

		return $parsed->toAsciiString();
	}
}

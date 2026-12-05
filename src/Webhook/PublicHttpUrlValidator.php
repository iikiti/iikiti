<?php

declare(strict_types=1);

namespace iikiti\CMS\Webhook;

/**
 * Validates outbound webhook URLs against SSRF (HTTPS only, no credentials,
 * standard port, and no loopback/private/reserved IP literals or localhost).
 */
final readonly class PublicHttpUrlValidator
{
	public function assertValid(string $url): string
	{
		$trimmed = trim($url);
		if ('' === $trimmed || strlen($trimmed) > 2048) {
			throw new \InvalidArgumentException('Webhook URL must be a non-empty HTTPS URL.');
		}

		$parsed = parse_url($trimmed);
		if (!is_array($parsed) || 'https' !== strtolower($parsed['scheme'] ?? '')) {
			throw new \InvalidArgumentException('Webhook URL must use the https scheme.');
		}
		if (isset($parsed['user']) || isset($parsed['pass'])) {
			throw new \InvalidArgumentException('Webhook URL must not contain embedded credentials.');
		}
		if (isset($parsed['port']) && 443 !== $parsed['port']) {
			throw new \InvalidArgumentException('Webhook URL must use standard HTTPS port 443.');
		}

		$host = strtolower(trim($parsed['host'] ?? '', '[]'));
		if ('' === $host || 'localhost' === $host || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
			throw new \InvalidArgumentException('Webhook URL host is not a public host.');
		}

		if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
			if (false === filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
				throw new \InvalidArgumentException('Webhook URL must not target private or reserved IP ranges.');
			}
			// Reject IPv4-mapped IPv6 literals (::ffff:...) and CGNAT (100.64.0.0/10).
			if (str_starts_with($host, '::ffff:')) {
				throw new \InvalidArgumentException('Webhook URL must not target IPv4-mapped IPv6 addresses.');
			}
			$ipLong = ip2long($host);
			if (false !== $ipLong && ($ipLong & 0xFFC00000) === 0x64400000) {
				throw new \InvalidArgumentException('Webhook URL must not target CGNAT IP ranges.');
			}
		}

		return $trimmed;
	}
}

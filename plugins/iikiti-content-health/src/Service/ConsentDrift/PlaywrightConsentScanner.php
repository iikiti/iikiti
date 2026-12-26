<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\ConsentDrift;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftIssue;
use Symfony\Component\Process\Process;

/**
 * Optional Playwright subprocess runner with strict DNS/IP SSRF blocking and
 * memoized availability check. Gracefully returns empty results when
 * `playwright` is not installed in the runtime environment.
 */
final class PlaywrightConsentScanner implements HeadlessConsentScannerInterface
{
	public const MAX_PAGES = 10;
	public const PER_PAGE_TIMEOUT_SECONDS = 20;

	private string $probeScript;
	private ?bool $available = null;

	public function __construct(?string $probeScript = null)
	{
		$this->probeScript = $probeScript ?? dirname(__DIR__, 3).'/tools/consent-drift-probe.mjs';
	}

	#[\Override]
	public function isAvailable(): bool
	{
		if (null !== $this->available) {
			return $this->available;
		}

		if (!is_file($this->probeScript)) {
			$this->available = false;

			return false;
		}

		$check = new Process(['node', '-e', "import('playwright').then(()=>process.exit(0)).catch(()=>process.exit(1))"]);
		$check->setTimeout(5);
		$check->run();

		$this->available = $check->isSuccessful();

		return $this->available;
	}

	/**
	 * Validates that a hostname resolves exclusively to public, routable IPv4
	 * and IPv6 addresses (blocks loopback, RFC1918, link-local/IMDS, CGNAT,
	 * IPv6 ULA/link-local, and IPv4-mapped IPv6 non-public addresses).
	 */
	public static function isPublicHost(string $host): bool
	{
		$cleanHost = strtolower(trim(explode(':', $host, 2)[0], '[]'));
		if (str_contains($host, ']:')) {
			$cleanHost = strtolower(trim(explode(']:', $host, 2)[0], '[]'));
		} elseif (false !== filter_var(trim($host, '[]'), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
			$cleanHost = strtolower(trim($host, '[]'));
		}

		if ('' === $cleanHost || 'localhost' === $cleanHost || str_ends_with($cleanHost, '.localhost') || str_ends_with($cleanHost, '.local')) {
			return false;
		}

		if (false !== filter_var($cleanHost, \FILTER_VALIDATE_IP)) {
			return self::isPublicIp($cleanHost);
		}

		$resolved = [];
		$ipv4 = gethostbynamel($cleanHost);
		if (is_array($ipv4)) {
			foreach ($ipv4 as $ip) {
				$resolved[] = $ip;
			}
		}

		$aaaa = @dns_get_record($cleanHost, \DNS_AAAA);
		if (is_array($aaaa)) {
			foreach ($aaaa as $record) {
				if (isset($record['ipv6']) && is_string($record['ipv6'])) {
					$resolved[] = $record['ipv6'];
				}
			}
		}

		if ([] === $resolved) {
			return false;
		}

		foreach ($resolved as $ip) {
			if (!self::isPublicIp($ip)) {
				return false;
			}
		}

		return true;
	}

	public static function isPublicIp(string $ip): bool
	{
		if (false === filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE)) {
			return false;
		}

		// IPv6 checks: handle IPv4-mapped addresses (::ffff:a.b.c.d), ULA (fc00::/7), and link-local (fe80::/10).
		if (str_contains($ip, ':')) {
			$packed = inet_pton($ip);
			if (false === $packed || 16 !== strlen($packed)) {
				return false;
			}
			// Check ::ffff:0:0/96 IPv4-mapped IPv6 addresses against IPv4 rules.
			if (str_starts_with($packed, str_repeat("\x00", 10)."\xff\xff")) {
				$mappedIpv4 = inet_ntop(substr($packed, 12, 4));

				return false !== $mappedIpv4 && self::isPublicIp($mappedIpv4);
			}
			$firstByte = ord($packed[0]);
			$secondByte = ord($packed[1]);
			if (($firstByte & 0xFE) === 0xFC) {
				return false; // fc00::/7 ULA
			}
			if (0xFE === $firstByte && ($secondByte & 0xC0) === 0x80) {
				return false; // fe80::/10 link-local
			}

			return true;
		}

		// Explicitly block IPv4 CGNAT 100.64.0.0/10 and link-local 169.254.0.0/16 (IMDS).
		$long = ip2long($ip);
		if (false === $long) {
			return false;
		}
		if (($long & 0xFFC00000) === 0x64400000) {
			return false;
		}
		if (($long & 0xFFFF0000) === 0xA9FE0000) {
			return false;
		}

		return true;
	}

	#[\Override]
	public function scanPaths(Site $site, array $paths): array
	{
		if (!$this->isAvailable() || [] === $paths) {
			return [];
		}

		$rawDomain = $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
		$primaryHost = is_string($rawDomain) ? trim($rawDomain) : '';
		if ('' === $primaryHost) {
			return [];
		}

		$baseUrl = str_starts_with($primaryHost, 'http://') || str_starts_with($primaryHost, 'https://') ?
			rtrim($primaryHost, '/') :
			'https://'.rtrim($primaryHost, '/');

		$targetHost = UriHelper::extractNormalizedHost($baseUrl);
		if (null === $targetHost || !self::isPublicHost($targetHost)) {
			return [];
		}

		$urls = [];
		foreach (array_slice($paths, 0, self::MAX_PAGES) as $path) {
			$normalizedPath = str_starts_with($path, '/') ? $path : '/'.$path;
			$targetUrl = $baseUrl.$normalizedPath;
			$safe = UriHelper::sanitizeWebUrl($targetUrl);
			if (null === $safe) {
				continue;
			}
			$urls[] = ['path' => $normalizedPath, 'url' => $safe];
		}

		if ([] === $urls) {
			return [];
		}

		$timeout = min(240, max(20, count($urls) * self::PER_PAGE_TIMEOUT_SECONDS));
		$process = new Process([
			'node',
			$this->probeScript,
			'--timeout-ms='.(self::PER_PAGE_TIMEOUT_SECONDS * 1000),
			json_encode($urls, \JSON_THROW_ON_ERROR),
		]);
		$process->setTimeout($timeout);
		$process->run();

		if (!$process->isSuccessful()) {
			return [];
		}

		$decoded = json_decode($process->getOutput(), true);
		if (!is_array($decoded)) {
			return [];
		}

		$findings = [];
		foreach ($decoded as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$path = is_string($entry['path'] ?? null) ? $entry['path'] : '/';
			foreach ((array) ($entry['cookies'] ?? []) as $cookieName) {
				if (is_string($cookieName) && '' !== $cookieName) {
					$findings[] = [
						'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_COOKIE,
						'identifier' => $cookieName,
						'origin' => null,
						'path' => $path,
						'signal' => 'headless_browser',
					];
				}
			}
			foreach ((array) ($entry['localStorage'] ?? []) as $key) {
				if (is_string($key) && '' !== $key) {
					$findings[] = [
						'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_STORAGE_KEY,
						'identifier' => 'localStorage:'.$key,
						'origin' => null,
						'path' => $path,
						'signal' => 'headless_browser',
					];
				}
			}
			foreach ((array) ($entry['sessionStorage'] ?? []) as $key) {
				if (is_string($key) && '' !== $key) {
					$findings[] = [
						'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_STORAGE_KEY,
						'identifier' => 'sessionStorage:'.$key,
						'origin' => null,
						'path' => $path,
						'signal' => 'headless_browser',
					];
				}
			}
			foreach ((array) ($entry['externalOrigins'] ?? []) as $origin) {
				if (is_string($origin) && '' !== $origin) {
					$findings[] = [
						'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_CONNECT_ORIGIN,
						'identifier' => $origin,
						'origin' => $origin,
						'path' => $path,
						'signal' => 'headless_browser',
					];
				}
			}
		}

		return $findings;
	}
}

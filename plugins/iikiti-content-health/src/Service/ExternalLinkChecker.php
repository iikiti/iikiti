<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentHealth\Dto\LinkCheckResult;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Uri\WhatWg\Url;

/**
 * SSRF-hardened external link checker using {@see UriHelper}, DNS resolution
 * with IP pinning, private/CGNAT/IPv4-mapped IPv6 blocking, manual redirect
 * hop re-validation, and HEAD -> streamed GET fallback.
 */
final readonly class ExternalLinkChecker
{
	private const MAX_REDIRECT_HOPS = 3;
	private const TIMEOUT_SECONDS = 8.0;
	private const MAX_GET_BYTES = 4096;

	/** @var callable(string): list<string> */
	private mixed $dnsResolver;

	/**
	 * @param (callable(string): list<string>)|null $dnsResolver Injectable for unit testing
	 */
	public function __construct(
		private HttpClientInterface $httpClient,
		?callable $dnsResolver = null,
	) {
		$this->dnsResolver = $dnsResolver ?? static function (string $host): array {
			$records = @dns_get_record($host, DNS_A | DNS_AAAA);
			if (!is_array($records)) {
				return [];
			}
			$ips = [];
			foreach ($records as $rec) {
				if (isset($rec['ip']) && is_string($rec['ip'])) {
					$ips[] = $rec['ip'];
				} elseif (isset($rec['ipv6']) && is_string($rec['ipv6'])) {
					$ips[] = $rec['ipv6'];
				}
			}

			return $ips;
		};
	}

	/**
	 * @param list<string> $excludedDomains
	 */
	public function checkUrl(string $rawUrl, array $excludedDomains = []): LinkCheckResult
	{
		$currentUrl = $rawUrl;

		for ($hop = 0; $hop <= self::MAX_REDIRECT_HOPS; ++$hop) {
			$validated = $this->validateAndPin($currentUrl, $excludedDomains);
			if ($validated instanceof LinkCheckResult) {
				return $validated;
			}
			[$urlString, $host, $pinnedIp] = $validated;

			$options = [
				'max_redirects' => 0,
				'timeout' => self::TIMEOUT_SECONDS,
				'max_duration' => self::TIMEOUT_SECONDS,
				'resolve' => [$host => $pinnedIp],
				'headers' => ['User-Agent' => 'iikiti-content-health/1.0'],
			];

			try {
				$response = $this->httpClient->request('HEAD', $urlString, $options);
				$status = $response->getStatusCode();
				if (in_array($status, [403, 405, 501], true)) {
					$response = $this->httpClient->request('GET', $urlString, $options);
					$status = $response->getStatusCode();
					$bytes = 0;
					foreach ($this->httpClient->stream($response, self::TIMEOUT_SECONDS) as $chunk) {
						$bytes += strlen($chunk->getContent());
						if ($bytes >= self::MAX_GET_BYTES) {
							$response->cancel();
							break;
						}
					}
				}
			} catch (\Throwable $e) {
				$msg = strtolower($e->getMessage());
				$reason = str_contains($msg, 'ssl') || str_contains($msg, 'tls') ? 'tls_error' : 'timeout';

				return LinkCheckResult::broken($reason, null, transient: true);
			}

			if ($status >= 200 && $status < 300) {
				return LinkCheckResult::ok($status);
			}
			if (in_array($status, [301, 302, 303, 307, 308], true)) {
				$headers = $response->getHeaders(false);
				$location = $headers['location'][0] ?? null;
				if (!is_string($location) || '' === trim($location)) {
					return LinkCheckResult::broken('invalid_redirect', $status);
				}
				if (self::MAX_REDIRECT_HOPS === $hop) {
					return LinkCheckResult::broken('redirect_loop', $status);
				}
				$resolvedRedirect = Url::parse(trim($location), new Url($urlString));
				if (null === $resolvedRedirect) {
					return LinkCheckResult::broken('invalid_redirect', $status);
				}
				$currentUrl = $resolvedRedirect->toAsciiString();
				continue;
			}
			if (404 === $status || 410 === $status) {
				return LinkCheckResult::broken('http_'.$status, $status, transient: false);
			}
			if (429 === $status || $status >= 500) {
				return LinkCheckResult::broken('http_'.$status, $status, transient: true);
			}

			return LinkCheckResult::broken('http_4xx', $status, transient: false);
		}

		return LinkCheckResult::broken('redirect_loop');
	}

	/**
	 * @param list<string> $excludedDomains
	 *
	 * @return array{0: string, 1: string, 2: string}|LinkCheckResult
	 */
	private function validateAndPin(string $rawUrl, array $excludedDomains): array|LinkCheckResult
	{
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($rawUrl, ['http', 'https'], allowCredentials: false, maxLength: 2048);
		if (null === $parsed) {
			return LinkCheckResult::broken('invalid_url');
		}

		$port = $parsed->getPort();
		if (null !== $port && !in_array($port, [80, 443], true)) {
			return LinkCheckResult::broken('blocked_port');
		}

		$rawAsciiHost = (string) $parsed->getAsciiHost();
		if (str_ends_with($rawAsciiHost, '.')) {
			return LinkCheckResult::broken('ssrf_blocked');
		}
		$host = strtolower($rawAsciiHost);
		if ('' === $host || 'localhost' === $host || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
			return LinkCheckResult::broken('ssrf_blocked');
		}

		foreach ($excludedDomains as $excluded) {
			$ex = strtolower(trim($excluded));
			if ('' !== $ex && ($host === $ex || str_ends_with($host, '.'.$ex))) {
				return LinkCheckResult::ok(200);
			}
		}

		$unwrapped = trim($host, '[]');
		if (false !== filter_var($unwrapped, FILTER_VALIDATE_IP)) {
			if (!$this->isPublicIp($unwrapped)) {
				return LinkCheckResult::broken('ssrf_blocked');
			}

			return [$parsed->toAsciiString(), $unwrapped, $unwrapped];
		}

		$ips = ($this->dnsResolver)($host);
		if ([] === $ips) {
			return LinkCheckResult::broken('dns_error', null, transient: true);
		}

		foreach ($ips as $ip) {
			if (!$this->isPublicIp($ip)) {
				return LinkCheckResult::broken('ssrf_blocked');
			}
		}

		return [$parsed->toAsciiString(), $host, $ips[0]];
	}

	public function isPublicIp(string $ip): bool
	{
		$normalized = trim($ip, '[]');
		if (false === filter_var($normalized, FILTER_VALIDATE_IP)) {
			return false;
		}
		// Unwrap both dotted-quad (::ffff:127.0.0.1) and hex (::ffff:7f00:1) IPv4-mapped IPv6 addresses
		$packed = @inet_pton($normalized);
		if (is_string($packed) && 16 === strlen($packed) && str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")) {
			$mappedV4 = @inet_ntop(substr($packed, 12, 4));
			if (!is_string($mappedV4)) {
				return false;
			}
			$normalized = $mappedV4;
		}
		if (false === filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return false;
		}
		if (IpUtils::checkIp($normalized, IpUtils::PRIVATE_SUBNETS)) {
			return false;
		}
		if (false !== filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			if (IpUtils::checkIp($normalized, '100.64.0.0/10')) {
				return false;
			}
		} else {
			$blockedV6 = ['::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/32', '2002::/16', '2001:db8::/32', 'ff00::/8'];
			if (IpUtils::checkIp($normalized, $blockedV6)) {
				return false;
			}
		}

		return true;
	}
}

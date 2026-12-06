<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Service;

use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Validates outbound webhook URLs and custom headers against SSRF, header
 * injection, and reserved protocol header spoofing.
 */
final readonly class WebhookUrlValidator
{
	public const MAX_URL_LENGTH = 2048;
	public const MAX_CUSTOM_HEADERS = 10;
	public const MAX_HEADER_VALUE_LENGTH = 1024;

	/** @var list<string> */
	private const FORBIDDEN_HEADERS = [
		'host',
		'content-length',
		'content-type',
		'transfer-encoding',
		'connection',
		'user-agent',
		'keep-alive',
		'te',
		'trailer',
		'upgrade',
		'proxy-authorization',
	];

	/** @var list<string> */
	private const FORBIDDEN_HEADER_PREFIXES = [
		'webhook-',
		'x-iikiti-',
	];

	/**
	 * @param ?callable(string):list<string> $dnsResolver Optional DNS resolver override for unit tests
	 */
	public function __construct(
		#[Autowire('%iikiti_webhooks_allow_http%')]
		private bool $allowHttp = false,
		#[Autowire('%iikiti_webhooks_allow_private_network%')]
		private bool $allowPrivateNetwork = false,
		private mixed $dnsResolver = null,
	) {
	}

	#[\NoDiscard]
	public function validateUrl(string $url): string
	{
		$trimmed = trim($url);
		if ('' === $trimmed || strlen($trimmed) > self::MAX_URL_LENGTH) {
			throw new \InvalidArgumentException(sprintf('Webhook URL must be between 1 and %d characters.', self::MAX_URL_LENGTH));
		}
		if (1 === preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
			throw new \InvalidArgumentException('Webhook URL must not contain control characters.');
		}

		$allowedSchemes = $this->allowHttp ? ['https', 'http'] : ['https'];
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($trimmed, $allowedSchemes, allowCredentials: false, allowFragment: false, maxLength: self::MAX_URL_LENGTH);
		if (null === $parsed) {
			throw new \InvalidArgumentException('Webhook URL must be a valid credential-free '.($this->allowHttp ? 'http(s)://' : 'https://').' URL without a fragment.');
		}

		$host = UriHelper::extractNormalizedHost($parsed->toAsciiString(), stripIpv6Brackets: true, stripTrailingDot: true) ?? '';
		if (!$this->allowPrivateNetwork) {
			$this->assertPublicHost($host);
		}

		return $parsed->toAsciiString();
	}

	/**
	 * Validates and normalizes custom headers.
	 *
	 * @param array<mixed,mixed> $headers
	 *
	 * @return array<string,string>
	 */
	#[\NoDiscard]
	public function validateCustomHeaders(array $headers): array
	{
		if (count($headers) > self::MAX_CUSTOM_HEADERS) {
			throw new \InvalidArgumentException(sprintf('At most %d custom headers are allowed.', self::MAX_CUSTOM_HEADERS));
		}

		$normalized = [];
		$seenLower = [];
		foreach ($headers as $name => $value) {
			if (!is_string($name) || !is_string($value)) {
				throw new \InvalidArgumentException('Custom header names and values must be strings.');
			}
			$trimmedName = trim($name);
			if ('' === $trimmedName || strlen($trimmedName) > 64 || 1 !== preg_match('/^[A-Za-z0-9-]+$/', $trimmedName)) {
				throw new \InvalidArgumentException(sprintf('Invalid custom header name "%s".', $trimmedName));
			}
			if (strlen($value) > self::MAX_HEADER_VALUE_LENGTH || 1 === preg_match('/[\x00-\x1F\x7F]/', $value)) {
				throw new \InvalidArgumentException(sprintf('Invalid value for custom header "%s".', $trimmedName));
			}

			$lower = strtolower($trimmedName);
			if (in_array($lower, self::FORBIDDEN_HEADERS, true)) {
				throw new \InvalidArgumentException(sprintf('Custom header "%s" is reserved and cannot be overridden.', $trimmedName));
			}
			foreach (self::FORBIDDEN_HEADER_PREFIXES as $prefix) {
				if (str_starts_with($lower, $prefix)) {
					throw new \InvalidArgumentException(sprintf('Custom header "%s" uses a reserved prefix.', $trimmedName));
				}
			}
			if (isset($seenLower[$lower])) {
				throw new \InvalidArgumentException(sprintf('Duplicate custom header "%s".', $trimmedName));
			}
			$seenLower[$lower] = true;
			$normalized[$trimmedName] = trim($value);
		}

		return $normalized;
	}

	private function assertPublicHost(string $host): void
	{
		if (
			'localhost' === $host ||
			str_ends_with($host, '.localhost') ||
			str_ends_with($host, '.local') ||
			str_ends_with($host, '.internal')
		) {
			throw new \InvalidArgumentException('Webhook target host cannot be a local or internal hostname.');
		}

		if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
			$this->assertPublicIp($host);

			return;
		}

		$ips = $this->resolveHostIps($host);
		if ([] === $ips) {
			throw new \InvalidArgumentException(sprintf('Webhook target host "%s" could not be resolved.', $host));
		}
		foreach ($ips as $ip) {
			$this->assertPublicIp($ip);
		}
	}

	/** @return list<string> */
	private function resolveHostIps(string $host): array
	{
		if (is_callable($this->dnsResolver)) {
			/** @var list<string> $resolved */
			$resolved = ($this->dnsResolver)($host);

			return $resolved;
		}

		$ips = [];
		$records = @dns_get_record($host, DNS_A | DNS_AAAA);
		if (is_array($records)) {
			foreach ($records as $record) {
				if (isset($record['ip']) && is_string($record['ip'])) {
					$ips[] = $record['ip'];
				} elseif (isset($record['ipv6']) && is_string($record['ipv6'])) {
					$ips[] = $record['ipv6'];
				}
			}
		}

		return array_values(array_unique($ips));
	}

	private function assertPublicIp(string $ip): void
	{
		$normalized = strtolower(trim($ip, '[]'));
		$packed = @inet_pton($normalized);
		if (is_string($packed) && 16 === strlen($packed) && "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" === substr($packed, 0, 12)) {
			$unwrapped = @inet_ntop(substr($packed, 12, 4));
			if (is_string($unwrapped)) {
				$normalized = $unwrapped;
			}
		}

		$public = filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
		if (false === $public || IpUtils::checkIp($normalized, IpUtils::PRIVATE_SUBNETS)) {
			throw new \InvalidArgumentException('Webhook target resolves to a private, loopback, or reserved IP address.');
		}

		// Explicitly reject CGNAT (100.64.0.0/10) which PHP's FILTER_FLAG_NO_PRIV_RANGE does not always filter.
		if (false !== filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			$long = ip2long($normalized);
			if (false !== $long && ($long & 0xFFC00000) === 0x64400000) {
				throw new \InvalidArgumentException('Webhook target resolves to a shared CGNAT IP address.');
			}
		}
	}
}

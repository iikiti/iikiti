<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Service;

use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Immutable configuration value object and SSRF endpoint validator for the
 * AI Prompt Page & Block Authoring plugin (`iikiti-ai-authoring`).
 */
#[Exclude]
final readonly class AiAuthoringConfig
{
	public const PLUGIN_SLUG = 'iikiti-ai-authoring';
	public const CONFIG_PROPERTY = 'plugin.iikiti-ai-authoring.config';
	public const API_KEY_SECRET_PROPERTY = 'plugin.iikiti-ai-authoring.api_key';
	public const ALLOW_PRIVATE_ENDPOINTS_ENV = 'AI_AUTHORING_ALLOW_PRIVATE_ENDPOINTS';

	public const PROVIDER_OPENAI = 'openai';
	public const PROVIDER_GEMINI = 'gemini';
	public const PROVIDER_ANTHROPIC = 'anthropic';
	public const PROVIDER_OLLAMA = 'ollama';

	/** @var list<string> */
	public const ALLOWED_PROVIDERS = [
		self::PROVIDER_OPENAI,
		self::PROVIDER_GEMINI,
		self::PROVIDER_ANTHROPIC,
		self::PROVIDER_OLLAMA,
	];

	/** @var array<string,string> */
	public const DEFAULT_ENDPOINTS = [
		self::PROVIDER_OPENAI => 'https://api.openai.com/v1',
		self::PROVIDER_GEMINI => 'https://generativelanguage.googleapis.com',
		self::PROVIDER_ANTHROPIC => 'https://api.anthropic.com',
		self::PROVIDER_OLLAMA => 'http://127.0.0.1:11434',
	];

	/** @var array<string,string> */
	public const DEFAULT_MODELS = [
		self::PROVIDER_OPENAI => 'gpt-4o-mini',
		self::PROVIDER_GEMINI => 'gemini-2.5-flash',
		self::PROVIDER_ANTHROPIC => 'claude-sonnet-4-20250514',
		self::PROVIDER_OLLAMA => 'llama3.1',
	];

	/** @var array<string,string> */
	public const ENV_API_KEYS = [
		self::PROVIDER_OPENAI => 'OPENAI_API_KEY',
		self::PROVIDER_GEMINI => 'GEMINI_API_KEY',
		self::PROVIDER_ANTHROPIC => 'ANTHROPIC_API_KEY',
	];

	public bool $enabled;
	public string $provider;
	public string $endpoint;
	public string $model;
	public string $apiKey;
	public string $apiKeySource;
	public int $timeoutSeconds;
	public int $maxBlocksPerGeneration;
	public int $maxTreeDepth;
	public int $maxRepairAttempts;
	public int $rateLimitPerMinute;
	public bool $includeSyncedComponents;
	public string $customInstructions;

	public function __construct(
		bool $enabled = false,
		string $provider = self::PROVIDER_OPENAI,
		string $endpoint = '',
		string $model = '',
		string $apiKey = '',
		string $apiKeySource = 'none',
		int $timeoutSeconds = 45,
		int $maxBlocksPerGeneration = 60,
		int $maxTreeDepth = 8,
		int $maxRepairAttempts = 1,
		int $rateLimitPerMinute = 10,
		bool $includeSyncedComponents = true,
		string $customInstructions = '',
	) {
		$normalizedProvider = strtolower(trim($provider));
		if (!in_array($normalizedProvider, self::ALLOWED_PROVIDERS, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported AI authoring provider "%s".', $provider));
		}

		$normalizedEndpoint = rtrim(trim($endpoint), '/');
		if ('' !== $normalizedEndpoint) {
			self::validateAndResolveEndpointUrl(
				$normalizedEndpoint,
				'endpoint',
				resolveDns: false,
				allowLoopbackHttp: self::PROVIDER_OLLAMA === $normalizedProvider,
			);
		}

		$normalizedModel = trim($model);
		if ('' === $normalizedModel) {
			$normalizedModel = self::DEFAULT_MODELS[$normalizedProvider];
		}
		if (strlen($normalizedModel) > 128 || 1 !== preg_match('/^[a-zA-Z0-9._:\/-]+$/D', $normalizedModel)) {
			throw new \InvalidArgumentException('Model identifier contains invalid characters.');
		}

		if ($timeoutSeconds < 5 || $timeoutSeconds > 120) {
			throw new \InvalidArgumentException('Timeout must be between 5 and 120 seconds.');
		}
		if ($maxBlocksPerGeneration < 5 || $maxBlocksPerGeneration > 150) {
			throw new \InvalidArgumentException('Max blocks per generation must be between 5 and 150.');
		}
		if ($maxTreeDepth < 2 || $maxTreeDepth > 12) {
			throw new \InvalidArgumentException('Max tree depth must be between 2 and 12.');
		}
		if ($maxRepairAttempts < 0 || $maxRepairAttempts > 2) {
			throw new \InvalidArgumentException('Max repair attempts must be between 0 and 2.');
		}
		if ($rateLimitPerMinute < 1 || $rateLimitPerMinute > 60) {
			throw new \InvalidArgumentException('Rate limit per minute must be between 1 and 60.');
		}

		$trimmedInstructions = trim($customInstructions);
		if (mb_strlen($trimmedInstructions, 'UTF-8') > 2000) {
			throw new \InvalidArgumentException('Custom instructions must not exceed 2000 characters.');
		}

		$this->enabled = $enabled;
		$this->provider = $normalizedProvider;
		$this->endpoint = $normalizedEndpoint;
		$this->model = $normalizedModel;
		$this->apiKey = trim($apiKey);
		$this->apiKeySource = '' !== $this->apiKey && in_array($apiKeySource, ['secret', 'env'], true) ?
			$apiKeySource :
			('' !== $this->apiKey ? 'env' : 'none');
		$this->timeoutSeconds = $timeoutSeconds;
		$this->maxBlocksPerGeneration = $maxBlocksPerGeneration;
		$this->maxTreeDepth = $maxTreeDepth;
		$this->maxRepairAttempts = $maxRepairAttempts;
		$this->rateLimitPerMinute = $rateLimitPerMinute;
		$this->includeSyncedComponents = $includeSyncedComponents;
		$this->customInstructions = $trimmedInstructions;
	}

	public function resolvedEndpoint(): string
	{
		return '' !== $this->endpoint ? $this->endpoint : self::DEFAULT_ENDPOINTS[$this->provider];
	}

	public function isLoopbackAllowed(): bool
	{
		return self::PROVIDER_OLLAMA === $this->provider;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toRedactedArray(): array
	{
		return [
			'enabled' => $this->enabled,
			'provider' => $this->provider,
			'endpoint' => $this->endpoint,
			'resolvedEndpoint' => $this->resolvedEndpoint(),
			'model' => $this->model,
			'apiKeyConfigured' => '' !== $this->apiKey,
			'apiKeySource' => $this->apiKeySource,
			'timeoutSeconds' => $this->timeoutSeconds,
			'maxBlocksPerGeneration' => $this->maxBlocksPerGeneration,
			'maxTreeDepth' => $this->maxTreeDepth,
			'maxRepairAttempts' => $this->maxRepairAttempts,
			'rateLimitPerMinute' => $this->rateLimitPerMinute,
			'includeSyncedComponents' => $this->includeSyncedComponents,
			'customInstructions' => $this->customInstructions,
		];
	}

	/**
	 * Validates an AI provider endpoint URL against SSRF risks and optionally
	 * resolves DNS to return a pinned IP address for HttpClient `resolve`.
	 *
	 * @return array{host:string, resolvedIp:?string}
	 */
	public static function validateAndResolveEndpointUrl(
		string $url,
		string $label = 'endpoint',
		bool $resolveDns = true,
		bool $allowLoopbackHttp = false,
	): array {
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, ['http', 'https'], allowCredentials: false);
		if (null === $parsed) {
			throw new \InvalidArgumentException(sprintf('Invalid %s URL host or credentials.', $label));
		}

		$scheme = $parsed->getScheme();
		$host = UriHelper::extractNormalizedHost($parsed->toAsciiString(), stripIpv6Brackets: true, stripTrailingDot: true) ?? '';

		$allowPrivate = self::isPrivateEndpointsAllowed();
		$isLoopbackHost = self::isLoopbackHost($host);

		if ('https' !== $scheme) {
			$httpPermitted = 'http' === $scheme && ($allowPrivate || ($allowLoopbackHttp && $isLoopbackHost));
			if (!$httpPermitted) {
				throw new \InvalidArgumentException(sprintf('%s URL must use HTTPS.', ucfirst($label)));
			}
		}

		$unbracketedHost = trim($host, '[]');
		if (false !== filter_var($unbracketedHost, FILTER_VALIDATE_IP)) {
			self::assertIpAllowed($unbracketedHost, $label, $allowPrivate, $allowLoopbackHttp);

			return ['host' => $unbracketedHost, 'resolvedIp' => null];
		}

		if (!$allowPrivate && !$allowLoopbackHttp && $isLoopbackHost) {
			throw new \InvalidArgumentException(sprintf('%s URL cannot target loopback addresses.', ucfirst($label)));
		}

		if (!$resolveDns) {
			return ['host' => $unbracketedHost, 'resolvedIp' => null];
		}

		$ips = self::resolveHostIps($unbracketedHost);
		if ([] === $ips) {
			if ($isLoopbackHost && ($allowPrivate || $allowLoopbackHttp)) {
				return ['host' => $unbracketedHost, 'resolvedIp' => '127.0.0.1'];
			}
			throw new \InvalidArgumentException(sprintf('Could not resolve %s host "%s".', $label, $host));
		}

		foreach ($ips as $ip) {
			self::assertIpAllowed($ip, $label, $allowPrivate, $allowLoopbackHttp);
		}

		return ['host' => $unbracketedHost, 'resolvedIp' => $ips[0]];
	}

	/**
	 * @return list<string>
	 */
	private static function resolveHostIps(string $host): array
	{
		$ips = [];
		$records = @dns_get_record($host, DNS_A | DNS_AAAA);
		if (is_array($records)) {
			foreach ($records as $record) {
				if (isset($record['ip']) && is_string($record['ip'])) {
					$ips[] = $record['ip'];
				}
				if (isset($record['ipv6']) && is_string($record['ipv6'])) {
					$ips[] = $record['ipv6'];
				}
			}
		}

		if ([] === $ips) {
			$fallback = gethostbynamel($host);
			if (is_array($fallback)) {
				foreach ($fallback as $ip) {
					$ips[] = $ip;
				}
			}
		}

		return array_values(array_unique($ips));
	}

	private static function isPrivateEndpointsAllowed(): bool
	{
		$raw = $_ENV[self::ALLOW_PRIVATE_ENDPOINTS_ENV] ?? $_SERVER[self::ALLOW_PRIVATE_ENDPOINTS_ENV] ?? getenv(self::ALLOW_PRIVATE_ENDPOINTS_ENV);

		return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes'], true);
	}

	private static function isLoopbackHost(string $host): bool
	{
		$clean = rtrim(trim(strtolower($host), '[]'), '.');

		return in_array($clean, ['localhost', '127.0.0.1', '::1'], true) ||
			str_ends_with($clean, '.localhost') ||
			(false !== filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && IpUtils::checkIp($clean, '127.0.0.0/8'));
	}

	private static function assertIpAllowed(string $ip, string $label, bool $allowPrivate, bool $allowLoopbackHttp): void
	{
		$normalized = strtolower(trim($ip, '[]'));
		$packed = @inet_pton($normalized);
		if (is_string($packed) && 16 === strlen($packed) && "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" === substr($packed, 0, 12)) {
			$unwrapped = @inet_ntop(substr($packed, 12, 4));
			if (is_string($unwrapped)) {
				$normalized = $unwrapped;
			}
		}
		// Unconditionally block link-local / cloud metadata addresses even when private endpoints are enabled.
		if (IpUtils::checkIp($normalized, ['169.254.0.0/16', 'fe80::/10', '0.0.0.0/8', '::/128'])) {
			throw new \InvalidArgumentException(sprintf('%s URL resolves to a disallowed link-local or metadata IP address.', ucfirst($label)));
		}
		if ($allowPrivate) {
			return;
		}
		if ($allowLoopbackHttp && self::isLoopbackHost($normalized)) {
			return;
		}
		if (
			false === filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ||
			IpUtils::checkIp($normalized, IpUtils::PRIVATE_SUBNETS)
		) {
			throw new \InvalidArgumentException(sprintf('%s URL resolves to a disallowed private or reserved IP address.', ucfirst($label)));
		}
	}
}

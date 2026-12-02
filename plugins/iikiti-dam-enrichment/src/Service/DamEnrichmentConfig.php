<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Service;

use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Value\LocaleTag;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Immutable configuration value object and SSRF endpoint validator for the
 * AI DAM Enrichment Processor plugin (`iikiti-dam-enrichment`).
 */
#[Exclude]
final readonly class DamEnrichmentConfig
{
	public const PLUGIN_SLUG = 'iikiti-dam-enrichment';
	public const API_KEY_SECRET_PROPERTY = 'plugin.iikiti-dam-enrichment.api_key';
	public const ALLOW_PRIVATE_ENDPOINTS_ENV = 'DAM_ENRICHMENT_ALLOW_PRIVATE_ENDPOINTS';

	public const PROVIDER_OPENAI = 'openai';
	public const PROVIDER_GEMINI = 'gemini';
	public const PROVIDER_OLLAMA = 'ollama';

	/** @var list<string> */
	public const ALLOWED_PROVIDERS = [
		self::PROVIDER_OPENAI,
		self::PROVIDER_GEMINI,
		self::PROVIDER_OLLAMA,
	];

	/** @var array<string,string> */
	public const DEFAULT_ENDPOINTS = [
		self::PROVIDER_OPENAI => 'https://api.openai.com/v1',
		self::PROVIDER_GEMINI => 'https://generativelanguage.googleapis.com',
		self::PROVIDER_OLLAMA => 'http://127.0.0.1:11434',
	];

	/** @var array<string,string> */
	public const DEFAULT_MODELS = [
		self::PROVIDER_OPENAI => 'gpt-4o-mini',
		self::PROVIDER_GEMINI => 'gemini-2.5-flash',
		self::PROVIDER_OLLAMA => 'llava',
	];

	public const OCR_MODE_LOCAL_TESSERACT = 'local_tesseract';
	public const OCR_MODE_VISION_LLM = 'vision_llm';
	public const OCR_MODE_DISABLED = 'disabled';

	/** @var list<string> */
	public const ALLOWED_OCR_MODES = [
		self::OCR_MODE_LOCAL_TESSERACT,
		self::OCR_MODE_VISION_LLM,
		self::OCR_MODE_DISABLED,
	];

	public bool $enabled;
	public string $provider;
	public string $endpoint;
	public string $model;
	public string $apiKey;
	public string $apiKeySource;
	public int $timeoutSeconds;
	public string $ocrMode;
	public string $tesseractLanguages;
	public int $ocrMaxPages;
	public int $scannedPdfMinChars;
	public bool $ocrImagesEnabled;
	public int $maxOcrBytes;
	/** @var list<string> */
	public array $localeOverrides;
	public int $maxLocalesPerRun;
	public string $tagNamespace;
	public int $maxTagsPerAsset;
	public bool $enrichPrivateAssets;
	public bool $allowLocalOcrOnPrivateAssets;
	public string $reviewerRoleKey;
	public bool $requireReviewBeforePublish;

	/**
	 * @param list<string> $localeOverrides
	 */
	public function __construct(
		bool $enabled = false,
		string $provider = self::PROVIDER_OPENAI,
		string $endpoint = '',
		string $model = '',
		string $apiKey = '',
		string $apiKeySource = 'none',
		int $timeoutSeconds = 30,
		string $ocrMode = self::OCR_MODE_LOCAL_TESSERACT,
		string $tesseractLanguages = 'eng',
		int $ocrMaxPages = 10,
		int $scannedPdfMinChars = 80,
		bool $ocrImagesEnabled = true,
		int $maxOcrBytes = 500000,
		array $localeOverrides = [],
		int $maxLocalesPerRun = 10,
		string $tagNamespace = 'asset',
		int $maxTagsPerAsset = 8,
		bool $enrichPrivateAssets = false,
		bool $allowLocalOcrOnPrivateAssets = true,
		string $reviewerRoleKey = 'ROLE_SITE_MANAGER',
		bool $requireReviewBeforePublish = false,
	) {
		$normalizedProvider = strtolower(trim($provider));
		if (!in_array($normalizedProvider, self::ALLOWED_PROVIDERS, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported AI enrichment provider "%s".', $provider));
		}

		$normalizedEndpoint = rtrim(trim($endpoint), '/');
		if ('' !== $normalizedEndpoint) {
			self::validateAndResolveEndpointUrl($normalizedEndpoint, 'endpoint', resolveDns: false);
		}

		$normalizedModel = trim($model);
		if ('' === $normalizedModel) {
			$normalizedModel = self::DEFAULT_MODELS[$normalizedProvider];
		}
		$normalizedModel = self::validateModelIdentifier($normalizedModel);

		if ($timeoutSeconds < 5 || $timeoutSeconds > 120) {
			throw new \InvalidArgumentException('Timeout must be between 5 and 120 seconds.');
		}

		$normalizedOcrMode = strtolower(trim($ocrMode));
		if (!in_array($normalizedOcrMode, self::ALLOWED_OCR_MODES, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported OCR mode "%s".', $ocrMode));
		}

		$normalizedLangs = strtolower(trim($tesseractLanguages));
		if ('' === $normalizedLangs || 1 !== preg_match('/^[a-z]{3}(?:\+[a-z]{3})*$/D', $normalizedLangs)) {
			throw new \InvalidArgumentException('Tesseract languages must use 3-letter ISO 639-2 codes separated by "+" (e.g. "eng" or "eng+fra").');
		}

		if ($ocrMaxPages < 1 || $ocrMaxPages > 50) {
			throw new \InvalidArgumentException('OCR max pages must be between 1 and 50.');
		}
		if ($scannedPdfMinChars < 0 || $scannedPdfMinChars > 2000) {
			throw new \InvalidArgumentException('Scanned PDF min chars threshold must be between 0 and 2000.');
		}
		if ($maxOcrBytes < 1000 || $maxOcrBytes > 1000000) {
			throw new \InvalidArgumentException('Max OCR bytes must be between 1000 and 1000000.');
		}
		if ($maxLocalesPerRun < 1 || $maxLocalesPerRun > 20) {
			throw new \InvalidArgumentException('Max locales per run must be between 1 and 20.');
		}

		$normalizedNamespace = strtolower(trim($tagNamespace));
		if ('' === $normalizedNamespace || strlen($normalizedNamespace) > 64 || 1 !== preg_match('/^[a-z0-9][a-z0-9._-]*$/D', $normalizedNamespace)) {
			throw new \InvalidArgumentException('Tag namespace must contain only lowercase letters, numbers, dots, underscores, or hyphens.');
		}
		if ($maxTagsPerAsset < 1 || $maxTagsPerAsset > 20) {
			throw new \InvalidArgumentException('Max tags per asset must be between 1 and 20.');
		}

		$normalizedRoleKey = strtoupper(trim($reviewerRoleKey));
		if (1 !== preg_match('/^[A-Z][A-Z0-9_]{1,127}$/D', $normalizedRoleKey)) {
			throw new \InvalidArgumentException('Reviewer role key must be a valid uppercase role identifier.');
		}

		$normalizedLocales = [];
		foreach ($localeOverrides as $locale) {
			$trimmed = trim($locale);
			if ('' === $trimmed) {
				continue;
			}
			$tag = (string) LocaleTag::fromString($trimmed);
			$normalizedLocales[$tag] = true;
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
		$this->ocrMode = $normalizedOcrMode;
		$this->tesseractLanguages = $normalizedLangs;
		$this->ocrMaxPages = $ocrMaxPages;
		$this->scannedPdfMinChars = $scannedPdfMinChars;
		$this->ocrImagesEnabled = $ocrImagesEnabled;
		$this->maxOcrBytes = $maxOcrBytes;
		$this->localeOverrides = array_keys($normalizedLocales);
		$this->maxLocalesPerRun = $maxLocalesPerRun;
		$this->tagNamespace = $normalizedNamespace;
		$this->maxTagsPerAsset = $maxTagsPerAsset;
		$this->enrichPrivateAssets = $enrichPrivateAssets;
		$this->allowLocalOcrOnPrivateAssets = $allowLocalOcrOnPrivateAssets;
		$this->reviewerRoleKey = $normalizedRoleKey;
		$this->requireReviewBeforePublish = $requireReviewBeforePublish;
	}

	/**
	 * @param array{
	 *     provider?: string,
	 *     endpoint?: string,
	 *     model?: string,
	 *     apiKey?: string,
	 *     timeoutSeconds?: int,
	 * } $envDefaults
	 */
	public static function fromApplicationAndEnv(
		?Application $application,
		?SecretsApi $secretsApi,
		array $envDefaults = [],
	): self {
		$stored = [];
		if (null !== $application) {
			$plugins = $application->getConfiguration()->get('plugins');
			if (is_array($plugins) && is_array($plugins[self::PLUGIN_SLUG] ?? null)) {
				$stored = $plugins[self::PLUGIN_SLUG];
			}
		}

		$provider = is_string($stored['provider'] ?? null) && '' !== trim($stored['provider']) ?
			$stored['provider'] :
			($envDefaults['provider'] ?? self::PROVIDER_OPENAI);

		$endpoint = is_string($stored['endpoint'] ?? null) ?
			$stored['endpoint'] :
			($envDefaults['endpoint'] ?? '');

		$model = is_string($stored['model'] ?? null) && '' !== trim($stored['model']) ?
			$stored['model'] :
			($envDefaults['model'] ?? '');

		$secretKey = null !== $application && null !== $secretsApi ?
			($secretsApi->get($application, self::API_KEY_SECRET_PROPERTY) ?? '') :
			'';
		if ('' !== trim($secretKey)) {
			$apiKey = $secretKey;
			$apiKeySource = 'secret';
		} else {
			$apiKey = $envDefaults['apiKey'] ?? '';
			$apiKeySource = '' !== trim($apiKey) ? 'env' : 'none';
		}

		$timeoutSeconds = isset($stored['timeoutSeconds']) && is_numeric($stored['timeoutSeconds']) ?
			(int) $stored['timeoutSeconds'] :
			($envDefaults['timeoutSeconds'] ?? 30);

		$localeOverrides = is_array($stored['localeOverrides'] ?? null) ?
			array_values(array_map('strval', $stored['localeOverrides'])) :
			[];

		return new self(
			enabled: (bool) ($stored['enabled'] ?? false),
			provider: $provider,
			endpoint: $endpoint,
			model: $model,
			apiKey: $apiKey,
			apiKeySource: $apiKeySource,
			timeoutSeconds: $timeoutSeconds,
			ocrMode: is_string($stored['ocrMode'] ?? null) ? $stored['ocrMode'] : self::OCR_MODE_LOCAL_TESSERACT,
			tesseractLanguages: is_string($stored['tesseractLanguages'] ?? null) ? $stored['tesseractLanguages'] : 'eng',
			ocrMaxPages: isset($stored['ocrMaxPages']) && is_numeric($stored['ocrMaxPages']) ? (int) $stored['ocrMaxPages'] : 10,
			scannedPdfMinChars: isset($stored['scannedPdfMinChars']) && is_numeric($stored['scannedPdfMinChars']) ? (int) $stored['scannedPdfMinChars'] : 80,
			ocrImagesEnabled: (bool) ($stored['ocrImagesEnabled'] ?? true),
			maxOcrBytes: isset($stored['maxOcrBytes']) && is_numeric($stored['maxOcrBytes']) ? (int) $stored['maxOcrBytes'] : 500000,
			localeOverrides: $localeOverrides,
			maxLocalesPerRun: isset($stored['maxLocalesPerRun']) && is_numeric($stored['maxLocalesPerRun']) ? (int) $stored['maxLocalesPerRun'] : 10,
			tagNamespace: is_string($stored['tagNamespace'] ?? null) ? $stored['tagNamespace'] : 'asset',
			maxTagsPerAsset: isset($stored['maxTagsPerAsset']) && is_numeric($stored['maxTagsPerAsset']) ? (int) $stored['maxTagsPerAsset'] : 8,
			enrichPrivateAssets: (bool) ($stored['enrichPrivateAssets'] ?? false),
			allowLocalOcrOnPrivateAssets: (bool) ($stored['allowLocalOcrOnPrivateAssets'] ?? true),
			reviewerRoleKey: is_string($stored['reviewerRoleKey'] ?? null) ? $stored['reviewerRoleKey'] : 'ROLE_SITE_MANAGER',
			requireReviewBeforePublish: (bool) ($stored['requireReviewBeforePublish'] ?? false),
		);
	}

	public function resolvedEndpoint(): string
	{
		return '' !== $this->endpoint ? $this->endpoint : self::DEFAULT_ENDPOINTS[$this->provider];
	}

	public function isConfigured(): bool
	{
		if (self::PROVIDER_OLLAMA === $this->provider) {
			return '' !== $this->resolvedEndpoint() && '' !== $this->model;
		}

		return '' !== $this->apiKey && '' !== $this->resolvedEndpoint() && '' !== $this->model;
	}

	public function isEndpointAllowed(): bool
	{
		try {
			self::validateAndResolveEndpointUrl($this->resolvedEndpoint(), 'endpoint', resolveDns: false);

			return true;
		} catch (\InvalidArgumentException) {
			return false;
		}
	}

	public static function allowPrivateEndpoints(): bool
	{
		$raw = $_ENV[self::ALLOW_PRIVATE_ENDPOINTS_ENV] ?? $_SERVER[self::ALLOW_PRIVATE_ENDPOINTS_ENV] ?? getenv(self::ALLOW_PRIVATE_ENDPOINTS_ENV);
		if (!is_string($raw) || '' === trim($raw)) {
			return false;
		}

		return in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
	}

	/**
	 * Validates an AI provider endpoint URL against SSRF rules.
	 *
	 * @return array{host:string,resolvedIp:?string}
	 */
	public static function validateAndResolveEndpointUrl(string $url, string $field = 'endpoint', bool $resolveDns = true): array
	{
		$trimmed = trim($url);
		$parts = parse_url($trimmed);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || '' === $parts['host']) {
			throw new \InvalidArgumentException(sprintf('%s must be a valid HTTP/HTTPS URL.', $field));
		}

		$scheme = strtolower($parts['scheme']);
		$allowPrivate = self::allowPrivateEndpoints();
		if ('https' !== $scheme && !($allowPrivate && 'http' === $scheme)) {
			throw new \InvalidArgumentException(sprintf('%s must use https:// (or http:// only when %s=true).', $field, self::ALLOW_PRIVATE_ENDPOINTS_ENV));
		}

		if (isset($parts['user']) || isset($parts['pass'])) {
			throw new \InvalidArgumentException(sprintf('%s must not contain embedded credentials.', $field));
		}

		$host = rtrim(strtolower(trim($parts['host'], '[]')), '.');
		if ('' === $host) {
			throw new \InvalidArgumentException(sprintf('%s must contain a valid hostname.', $field));
		}
		if (!$allowPrivate && ('localhost' === $host || 'localhost.localdomain' === $host || str_ends_with($host, '.localhost'))) {
			throw new \InvalidArgumentException(sprintf('%s cannot target loopback hosts unless %s=true.', $field, self::ALLOW_PRIVATE_ENDPOINTS_ENV));
		}

		if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
			if (!$allowPrivate && !self::isPublicIp($host)) {
				throw new \InvalidArgumentException(sprintf('%s cannot target private or reserved IP addresses.', $field));
			}

			return ['host' => $host, 'resolvedIp' => $host];
		}

		if (!$resolveDns) {
			return ['host' => $host, 'resolvedIp' => null];
		}

		$records = @dns_get_record($host, DNS_A + DNS_AAAA);
		if (!is_array($records) || [] === $records) {
			$fallback = gethostbyname($host);
			if ($fallback === $host || false === filter_var($fallback, FILTER_VALIDATE_IP)) {
				throw new \InvalidArgumentException(sprintf('%s host "%s" could not be resolved.', $field, $host));
			}
			if (!$allowPrivate && !self::isPublicIp($fallback)) {
				throw new \InvalidArgumentException(sprintf('%s host "%s" resolves to a private or reserved IP.', $field, $host));
			}

			return ['host' => $host, 'resolvedIp' => $fallback];
		}

		$resolvedIp = null;
		foreach ($records as $record) {
			$ip = $record['ip'] ?? $record['ipv6'] ?? null;
			if (!is_string($ip) || false === filter_var($ip, FILTER_VALIDATE_IP)) {
				continue;
			}
			if (!$allowPrivate && !self::isPublicIp($ip)) {
				throw new \InvalidArgumentException(sprintf('%s host "%s" resolves to a private or reserved IP.', $field, $host));
			}
			$resolvedIp ??= $ip;
		}

		if (null === $resolvedIp) {
			throw new \InvalidArgumentException(sprintf('%s host "%s" did not resolve to an IP address.', $field, $host));
		}

		return ['host' => $host, 'resolvedIp' => $resolvedIp];
	}

	public static function validateModelIdentifier(string $model): string
	{
		$trimmed = trim($model);
		if ('' === $trimmed || strlen($trimmed) > 128 || 1 !== preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:\/-]{0,127}$/D', $trimmed)) {
			throw new \InvalidArgumentException('Model identifier contains invalid characters.');
		}

		return $trimmed;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toPublicArray(): array
	{
		return [
			'enabled' => $this->enabled,
			'provider' => $this->provider,
			'endpoint' => $this->endpoint,
			'resolvedEndpoint' => $this->resolvedEndpoint(),
			'model' => $this->model,
			'hasApiKey' => '' !== $this->apiKey,
			'apiKeySource' => $this->apiKeySource,
			'timeoutSeconds' => $this->timeoutSeconds,
			'ocrMode' => $this->ocrMode,
			'tesseractLanguages' => $this->tesseractLanguages,
			'ocrMaxPages' => $this->ocrMaxPages,
			'scannedPdfMinChars' => $this->scannedPdfMinChars,
			'ocrImagesEnabled' => $this->ocrImagesEnabled,
			'maxOcrBytes' => $this->maxOcrBytes,
			'localeOverrides' => $this->localeOverrides,
			'maxLocalesPerRun' => $this->maxLocalesPerRun,
			'tagNamespace' => $this->tagNamespace,
			'maxTagsPerAsset' => $this->maxTagsPerAsset,
			'enrichPrivateAssets' => $this->enrichPrivateAssets,
			'allowLocalOcrOnPrivateAssets' => $this->allowLocalOcrOnPrivateAssets,
			'reviewerRoleKey' => $this->reviewerRoleKey,
			'requireReviewBeforePublish' => $this->requireReviewBeforePublish,
			'configured' => $this->isConfigured(),
			'endpointAllowed' => $this->isEndpointAllowed(),
			'allowPrivateEndpoints' => self::allowPrivateEndpoints(),
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	public function __debugInfo(): array
	{
		$info = $this->toPublicArray();
		$info['apiKey'] = '' !== $this->apiKey ? '[REDACTED]' : '';

		return $info;
	}

	private static function isPublicIp(string $ip): bool
	{
		$packed = @inet_pton($ip);
		if (false === $packed) {
			return false;
		}

		// IPv6: unwrap IPv4-mapped (::ffff:0:0/96) and block IPv4-compatible (::/96) and NAT64 (64:ff9b::/96, 64:ff9b:1::/48)
		if (16 === strlen($packed)) {
			$hex = bin2hex($packed);
			if (str_starts_with($hex, '00000000000000000000ffff')) {
				$v4 = inet_ntop(substr($packed, 12));

				return is_string($v4) && self::isPublicIp($v4);
			}
			if (str_starts_with($hex, '000000000000000000000000') ||
				str_starts_with($hex, '0064ff9b0000000000000000') ||
				str_starts_with($hex, '0064ff9b0001')) {
				return false;
			}
		}

		// IPv4: block CGNAT 100.64.0.0/10 in addition to PHP's private & reserved ranges
		if (4 === strlen($packed)) {
			$long = ip2long($ip);
			if (false !== $long && ($long & 0xFFC00000) === 0x64400000) {
				return false;
			}
		}

		return false !== filter_var(
			$ip,
			FILTER_VALIDATE_IP,
			FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
		);
	}
}

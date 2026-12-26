<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Service;

use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Immutable configuration value object for the Hybrid / Semantic Search plugin.
 */
#[Exclude]
final readonly class SemanticSearchConfig
{
	public const PLUGIN_SLUG = 'iikiti-semantic-search';
	public const API_KEY_SECRET_PROPERTY = 'plugin.iikiti-semantic-search.api_key';
	public const ALLOW_PRIVATE_ENDPOINTS_ENV = 'SEMANTIC_SEARCH_ALLOW_PRIVATE_ENDPOINTS';

	public const PROVIDER_OPENAI = 'openai';
	public const PROVIDER_OLLAMA = 'ollama';
	public const PROVIDER_GEMINI = 'gemini';

	/** @var list<string> */
	public const ALLOWED_PROVIDERS = [
		self::PROVIDER_OPENAI,
		self::PROVIDER_OLLAMA,
		self::PROVIDER_GEMINI,
	];

	/** @var array<string,string> */
	public const DEFAULT_ENDPOINTS = [
		self::PROVIDER_OPENAI => 'https://api.openai.com/v1',
		self::PROVIDER_OLLAMA => 'http://127.0.0.1:11434',
		self::PROVIDER_GEMINI => 'https://generativelanguage.googleapis.com',
	];

	/** @var array<string,string> */
	public const DEFAULT_MODELS = [
		self::PROVIDER_OPENAI => 'text-embedding-3-small',
		self::PROVIDER_OLLAMA => 'nomic-embed-text',
		self::PROVIDER_GEMINI => 'gemini-embedding-001',
	];

	/** @var array<string,int> */
	public const DEFAULT_DIMENSIONS = [
		self::PROVIDER_OPENAI => 1536,
		self::PROVIDER_OLLAMA => 768,
		self::PROVIDER_GEMINI => 768,
	];

	/** @var array<string,string> */
	public const DEFAULT_VISION_MODELS = [
		self::PROVIDER_OPENAI => 'gpt-4o-mini',
		self::PROVIDER_OLLAMA => 'llava',
		self::PROVIDER_GEMINI => 'gemini-2.5-flash',
	];

	public string $provider;
	public string $endpoint;
	public string $model;
	public int $dimensions;
	public string $apiKey;
	public int $rrfK;
	public float $lexicalWeight;
	public float $semanticWeight;
	public float $minSimilarity;
	public int $candidateMultiplier;
	public int $chunkMaxChars;
	public int $chunkOverlapChars;
	public int $maxChunksPerObject;
	public int $queryTimeoutMs;
	/** @var list<string> */
	public array $hybridIndexSlugs;
	public bool $visionCaptioningEnabled;
	public string $visionModel;
	public bool $captionPrivateAssets;
	/** @var list<string> */
	public const ALLOWED_RELATED_CONTENT_TYPES = ['product', 'event', 'customcontententry'];

	public bool $embedPrivateAssets;
	public string $apiKeySource;
	/** @var list<string> */
	public array $relatedContentTypes;

	/**
	 * @param list<string> $hybridIndexSlugs
	 * @param list<string> $relatedContentTypes
	 */
	public function __construct(
		string $provider = self::PROVIDER_OPENAI,
		string $endpoint = '',
		string $model = '',
		int $dimensions = 0,
		string $apiKey = '',
		int $rrfK = 60,
		float $lexicalWeight = 1.0,
		float $semanticWeight = 1.0,
		float $minSimilarity = 0.25,
		int $candidateMultiplier = 4,
		int $chunkMaxChars = 1500,
		int $chunkOverlapChars = 200,
		int $maxChunksPerObject = 32,
		int $queryTimeoutMs = 2500,
		array $hybridIndexSlugs = ['frontend', 'admin'],
		bool $visionCaptioningEnabled = false,
		string $visionModel = '',
		bool $captionPrivateAssets = false,
		bool $embedPrivateAssets = false,
		string $apiKeySource = 'none',
		array $relatedContentTypes = [],
	) {
		$normalizedProvider = strtolower(trim($provider));
		if (!in_array($normalizedProvider, self::ALLOWED_PROVIDERS, true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported embedding provider "%s".', $provider));
		}

		$normalizedEndpoint = rtrim(trim($endpoint), '/');
		$normalizedModel = trim($model);
		if ('' === $normalizedModel) {
			$normalizedModel = self::DEFAULT_MODELS[$normalizedProvider];
		}
		$normalizedModel = self::validateModelIdentifier($normalizedModel, 'model');

		$normalizedVisionModel = trim($visionModel);
		if ('' !== $normalizedVisionModel) {
			$normalizedVisionModel = self::validateModelIdentifier($normalizedVisionModel, 'visionModel');
		}

		$resolvedDimensions = $dimensions > 0 ? $dimensions : self::DEFAULT_DIMENSIONS[$normalizedProvider];
		if ($resolvedDimensions < 64 || $resolvedDimensions > 4000) {
			throw new \InvalidArgumentException('Embedding dimensions must be between 64 and 4000.');
		}

		if ($rrfK < 1 || $rrfK > 200) {
			throw new \InvalidArgumentException('RRF k constant must be between 1 and 200.');
		}
		if ($lexicalWeight < 0.0 || $lexicalWeight > 10.0 || $semanticWeight < 0.0 || $semanticWeight > 10.0) {
			throw new \InvalidArgumentException('Lexical and semantic weights must be between 0.0 and 10.0.');
		}
		if ($minSimilarity < 0.0 || $minSimilarity > 1.0) {
			throw new \InvalidArgumentException('Minimum similarity must be between 0.0 and 1.0.');
		}
		if ($candidateMultiplier < 2 || $candidateMultiplier > 10) {
			throw new \InvalidArgumentException('Candidate multiplier must be between 2 and 10.');
		}
		if ($chunkMaxChars < 300 || $chunkMaxChars > 4000) {
			throw new \InvalidArgumentException('Chunk max characters must be between 300 and 4000.');
		}
		if ($chunkOverlapChars < 0 || $chunkOverlapChars >= $chunkMaxChars || $chunkOverlapChars > 500) {
			throw new \InvalidArgumentException('Chunk overlap must be between 0 and min(500, chunkMaxChars - 1).');
		}
		if ($maxChunksPerObject < 1 || $maxChunksPerObject > 64) {
			throw new \InvalidArgumentException('Max chunks per object must be between 1 and 64.');
		}
		if ($queryTimeoutMs < 500 || $queryTimeoutMs > 10000) {
			throw new \InvalidArgumentException('Query timeout must be between 500 and 10000 ms.');
		}

		$normalizedSlugs = [];
		foreach ($hybridIndexSlugs as $slug) {
			$trimmedSlug = strtolower(trim($slug));
			if ('' !== $trimmedSlug && 1 === preg_match('/^[a-z0-9_-]{1,128}$/', $trimmedSlug)) {
				$normalizedSlugs[] = $trimmedSlug;
			}
		}

		$this->provider = $normalizedProvider;
		$this->endpoint = $normalizedEndpoint;
		$this->model = $normalizedModel;
		$this->dimensions = $resolvedDimensions;
		$this->apiKey = trim($apiKey);
		$this->rrfK = $rrfK;
		$this->lexicalWeight = $lexicalWeight;
		$this->semanticWeight = $semanticWeight;
		$this->minSimilarity = $minSimilarity;
		$this->candidateMultiplier = $candidateMultiplier;
		$this->chunkMaxChars = $chunkMaxChars;
		$this->chunkOverlapChars = $chunkOverlapChars;
		$this->maxChunksPerObject = $maxChunksPerObject;
		$this->queryTimeoutMs = $queryTimeoutMs;
		$this->hybridIndexSlugs = array_values(array_unique($normalizedSlugs));
		$this->visionCaptioningEnabled = $visionCaptioningEnabled;
		$this->visionModel = $normalizedVisionModel;
		$this->captionPrivateAssets = $captionPrivateAssets;
		$normalizedRelatedTypes = [];
		foreach ($relatedContentTypes as $relType) {
			$trimmedType = strtolower(trim($relType));
			if (in_array($trimmedType, self::ALLOWED_RELATED_CONTENT_TYPES, true)) {
				$normalizedRelatedTypes[] = $trimmedType;
			}
		}

		$this->embedPrivateAssets = $embedPrivateAssets;
		$this->relatedContentTypes = array_values(array_unique($normalizedRelatedTypes));
		$this->apiKeySource = '' !== $this->apiKey && in_array($apiKeySource, ['secret', 'env'], true) ?
			$apiKeySource :
			('' !== $this->apiKey ? 'env' : 'none');
	}

	/**
	 * @param array{
	 *     provider?: string,
	 *     endpoint?: string,
	 *     model?: string,
	 *     dimensions?: int,
	 *     apiKey?: string,
	 *     queryTimeoutMs?: int,
	 * } $envDefaults
	 */
	public static function fromApplicationAndEnv(
		?Application $application,
		?SecretsApi $secretsApi,
		array $envDefaults = [],
	): self {
		$stored = null !== $application ?
			(array) $application->getConfiguration()->getPluginConfiguration(self::PLUGIN_SLUG) :
			[];

		$rawEnvProvider = strtolower(self::nonEmptyString($envDefaults['provider'] ?? null) ?? self::PROVIDER_OPENAI);
		$envProvider = in_array($rawEnvProvider, self::ALLOWED_PROVIDERS, true) ? $rawEnvProvider : self::PROVIDER_OPENAI;
		$rawEnvEndpoint = rtrim(trim($envDefaults['endpoint'] ?? ''), '/');
		$envResolvedEndpoint = '' !== $rawEnvEndpoint ? $rawEnvEndpoint : self::DEFAULT_ENDPOINTS[$envProvider];

		$provider = self::nonEmptyString($stored['provider'] ?? null) ??
			self::nonEmptyString($envDefaults['provider'] ?? null) ??
			self::PROVIDER_OPENAI;
		if (!in_array(strtolower($provider), self::ALLOWED_PROVIDERS, true)) {
			$provider = self::PROVIDER_OPENAI;
		}
		$provider = strtolower($provider);

		$endpoint = array_key_exists('endpoint', $stored) && is_string($stored['endpoint']) ?
			$stored['endpoint'] :
			($envDefaults['endpoint'] ?? '');
		$normalizedEndpoint = rtrim(trim($endpoint), '/');
		$effectiveResolvedEndpoint = '' !== $normalizedEndpoint ? $normalizedEndpoint : self::DEFAULT_ENDPOINTS[$provider];

		$model = self::nonEmptyString($stored['model'] ?? null) ??
			self::nonEmptyString($envDefaults['model'] ?? null) ??
			self::DEFAULT_MODELS[$provider];

		$dimensions = isset($stored['dimensions']) && is_numeric($stored['dimensions']) ?
			(int) $stored['dimensions'] :
			($envDefaults['dimensions'] ?? 0);
		if ($dimensions <= 0) {
			$dimensions = self::DEFAULT_DIMENSIONS[$provider];
		}

		$apiKey = '';
		$apiKeySource = 'none';
		if (null !== $application && null !== $secretsApi) {
			try {
				$storedSecret = $secretsApi->get($application, self::API_KEY_SECRET_PROPERTY);
				if (is_string($storedSecret) && '' !== trim($storedSecret)) {
					$apiKey = trim($storedSecret);
					$apiKeySource = 'secret';
				}
			} catch (\Throwable) {
				// Fall back to env API key when secrets keyring is unavailable.
			}
		}
		if ('' === $apiKey && $provider === $envProvider && $effectiveResolvedEndpoint === $envResolvedEndpoint) {
			$envKey = self::nonEmptyString($envDefaults['apiKey'] ?? null);
			if (null !== $envKey) {
				$apiKey = $envKey;
				$apiKeySource = 'env';
			}
		}

		$hybridIndexSlugs = ['frontend', 'admin'];
		if (array_key_exists('hybridIndexSlugs', $stored) && is_array($stored['hybridIndexSlugs'])) {
			$hybridIndexSlugs = array_values(array_filter($stored['hybridIndexSlugs'], 'is_string'));
		}

		$relatedContentTypes = [];
		if (array_key_exists('relatedContentTypes', $stored) && is_array($stored['relatedContentTypes'])) {
			$relatedContentTypes = array_values(array_filter($stored['relatedContentTypes'], 'is_string'));
		}

		return new self(
			provider: $provider,
			endpoint: $endpoint,
			model: $model,
			dimensions: $dimensions,
			apiKey: $apiKey,
			rrfK: isset($stored['rrfK']) && is_numeric($stored['rrfK']) ? (int) $stored['rrfK'] : 60,
			lexicalWeight: isset($stored['lexicalWeight']) && is_numeric($stored['lexicalWeight']) ? (float) $stored['lexicalWeight'] : 1.0,
			semanticWeight: isset($stored['semanticWeight']) && is_numeric($stored['semanticWeight']) ? (float) $stored['semanticWeight'] : 1.0,
			minSimilarity: isset($stored['minSimilarity']) && is_numeric($stored['minSimilarity']) ? (float) $stored['minSimilarity'] : 0.25,
			candidateMultiplier: isset($stored['candidateMultiplier']) && is_numeric($stored['candidateMultiplier']) ? (int) $stored['candidateMultiplier'] : 4,
			chunkMaxChars: isset($stored['chunkMaxChars']) && is_numeric($stored['chunkMaxChars']) ? (int) $stored['chunkMaxChars'] : 1500,
			chunkOverlapChars: isset($stored['chunkOverlapChars']) && is_numeric($stored['chunkOverlapChars']) ? (int) $stored['chunkOverlapChars'] : 200,
			maxChunksPerObject: isset($stored['maxChunksPerObject']) && is_numeric($stored['maxChunksPerObject']) ? (int) $stored['maxChunksPerObject'] : 32,
			queryTimeoutMs: isset($stored['queryTimeoutMs']) && is_numeric($stored['queryTimeoutMs']) ?
				(int) $stored['queryTimeoutMs'] :
				($envDefaults['queryTimeoutMs'] ?? 2500),
			hybridIndexSlugs: $hybridIndexSlugs,
			visionCaptioningEnabled: (bool) ($stored['visionCaptioningEnabled'] ?? false),
			visionModel: is_string($stored['visionModel'] ?? null) ? $stored['visionModel'] : '',
			captionPrivateAssets: (bool) ($stored['captionPrivateAssets'] ?? false),
			embedPrivateAssets: (bool) ($stored['embedPrivateAssets'] ?? false),
			apiKeySource: $apiKeySource,
			relatedContentTypes: $relatedContentTypes,
		);
	}

	public function resolvedEndpoint(): string
	{
		if ('' !== $this->endpoint) {
			return $this->endpoint;
		}

		return self::DEFAULT_ENDPOINTS[$this->provider];
	}

	public function resolvedVisionModel(): string
	{
		if ('' !== $this->visionModel) {
			return $this->visionModel;
		}

		return self::DEFAULT_VISION_MODELS[$this->provider];
	}

	public function requiresApiKey(): bool
	{
		return self::PROVIDER_OLLAMA !== $this->provider;
	}

	public function isConfigured(): bool
	{
		return !$this->requiresApiKey() || '' !== $this->apiKey;
	}

	public function isEndpointAllowed(): bool
	{
		try {
			self::assertSafeEndpointUrl($this->resolvedEndpoint(), 'endpoint', resolveDns: false);

			return true;
		} catch (\InvalidArgumentException) {
			return false;
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toSanitizedArray(): array
	{
		return [
			'provider' => $this->provider,
			'endpoint' => $this->endpoint,
			'resolvedEndpoint' => $this->resolvedEndpoint(),
			'endpointAllowed' => $this->isEndpointAllowed(),
			'allowPrivateEndpoints' => self::allowsPrivateEndpoints(),
			'model' => $this->model,
			'dimensions' => $this->dimensions,
			'hasApiKey' => '' !== $this->apiKey,
			'apiKeySource' => $this->apiKeySource,
			'apiKeyMasked' => '' !== $this->apiKey ? '********' : '',
			'rrfK' => $this->rrfK,
			'lexicalWeight' => $this->lexicalWeight,
			'semanticWeight' => $this->semanticWeight,
			'minSimilarity' => $this->minSimilarity,
			'candidateMultiplier' => $this->candidateMultiplier,
			'chunkMaxChars' => $this->chunkMaxChars,
			'chunkOverlapChars' => $this->chunkOverlapChars,
			'maxChunksPerObject' => $this->maxChunksPerObject,
			'queryTimeoutMs' => $this->queryTimeoutMs,
			'hybridIndexSlugs' => $this->hybridIndexSlugs,
			'visionCaptioningEnabled' => $this->visionCaptioningEnabled,
			'visionModel' => $this->visionModel,
			'resolvedVisionModel' => $this->resolvedVisionModel(),
			'captionPrivateAssets' => $this->captionPrivateAssets,
			'embedPrivateAssets' => $this->embedPrivateAssets,
			'relatedContentTypes' => $this->relatedContentTypes,
			'configured' => $this->isConfigured(),
		];
	}

	public static function validateModelIdentifier(string $model, string $field = 'model'): string
	{
		$trimmed = trim($model);
		if ('' === $trimmed ||
			strlen($trimmed) > 128 ||
			1 !== preg_match('/^[A-Za-z0-9._:\/-]+$/', $trimmed) ||
			str_contains($trimmed, '..') ||
			str_starts_with($trimmed, '/')
		) {
			throw new \InvalidArgumentException(sprintf('Field "%s" contains an invalid model identifier.', $field));
		}

		return $trimmed;
	}

	public static function allowsPrivateEndpoints(): bool
	{
		$raw = $_ENV[self::ALLOW_PRIVATE_ENDPOINTS_ENV] ??
			$_SERVER[self::ALLOW_PRIVATE_ENDPOINTS_ENV] ??
			getenv(self::ALLOW_PRIVATE_ENDPOINTS_ENV);

		if (is_bool($raw)) {
			return $raw;
		}
		if (!is_string($raw)) {
			return false;
		}

		return in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
	}

	/**
	 * Validates that an HTTP(S) embedding or vision endpoint URL does not target
	 * loopback, link-local, private, or reserved IP addresses or internal hostnames
	 * unless explicitly permitted via `SEMANTIC_SEARCH_ALLOW_PRIVATE_ENDPOINTS=true`.
	 */
	public static function assertSafeEndpointUrl(
		string $url,
		string $field = 'endpoint',
		?bool $allowPrivateEndpoints = null,
		bool $resolveDns = true,
	): string {
		return self::validateAndResolveEndpointUrl($url, $field, $allowPrivateEndpoints, $resolveDns)['url'];
	}

	/**
	 * @return array{url:string,host:string,resolvedIp:?string}
	 */
	public static function validateAndResolveEndpointUrl(
		string $url,
		string $field = 'endpoint',
		?bool $allowPrivateEndpoints = null,
		bool $resolveDns = true,
	): array {
		$trimmed = rtrim(trim($url), '/');
		if ('' === $trimmed || 1 === preg_match('/[\x00-\x1f\x7f]/', $trimmed)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a valid HTTP(S) URL.', $field));
		}

		$parsed = UriHelper::parseAbsoluteAuthorityUrl($trimmed, ['http', 'https'], allowCredentials: false, allowQuery: false, allowFragment: false);
		if (null === $parsed) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a valid HTTP(S) URL without embedded credentials, query strings, or fragments.', $field));
		}

		$scheme = $parsed->getScheme();
		$rawHostRaw = (string) $parsed->getAsciiHost();
		if (str_ends_with($rawHostRaw, '.')) {
			throw new \InvalidArgumentException(sprintf('Field "%s" cannot contain a trailing dot in the hostname.', $field));
		}
		$rawHost = strtolower($rawHostRaw);

		$host = str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']') ?
			substr($rawHost, 1, -1) :
			$rawHost;

		$allowPrivate = $allowPrivateEndpoints ?? self::allowsPrivateEndpoints();
		if ($allowPrivate) {
			return [
				'url' => $trimmed,
				'host' => $host,
				'resolvedIp' => null,
			];
		}

		if ('https' !== $scheme) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must use HTTPS unless %s=true is set.', $field, self::ALLOW_PRIVATE_ENDPOINTS_ENV));
		}

		if (
			'localhost' === $host ||
			str_ends_with($host, '.localhost') ||
			str_ends_with($host, '.local') ||
			str_ends_with($host, '.internal') ||
			str_ends_with($host, '.localdomain') ||
			str_ends_with($host, '.home.arpa')
		) {
			throw new \InvalidArgumentException(sprintf('Field "%s" cannot target localhost or internal hostnames unless %s=true is set.', $field, self::ALLOW_PRIVATE_ENDPOINTS_ENV));
		}

		if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
			if (!self::isPublicIp($host)) {
				throw new \InvalidArgumentException(sprintf('Field "%s" cannot target private, loopback, link-local, or reserved IP addresses unless %s=true is set.', $field, self::ALLOW_PRIVATE_ENDPOINTS_ENV));
			}

			return [
				'url' => $trimmed,
				'host' => $host,
				'resolvedIp' => null,
			];
		}

		$pinnedIp = null;
		if ($resolveDns) {
			$resolvedIps = [];
			$records = @dns_get_record($host, DNS_A | DNS_AAAA);
			if (is_array($records)) {
				foreach ($records as $record) {
					if (isset($record['ip']) && is_string($record['ip'])) {
						$resolvedIps[] = $record['ip'];
					}
					if (isset($record['ipv6']) && is_string($record['ipv6'])) {
						$resolvedIps[] = $record['ipv6'];
					}
				}
			}
			if ([] === $resolvedIps) {
				$ipv4List = @gethostbynamel($host);
				if (is_array($ipv4List)) {
					$resolvedIps = $ipv4List;
				}
			}
			if ([] === $resolvedIps) {
				throw new \InvalidArgumentException(sprintf('Field "%s" could not be resolved to a public IP address.', $field));
			}
			foreach ($resolvedIps as $ip) {
				if (!self::isPublicIp($ip)) {
					throw new \InvalidArgumentException(sprintf('Field "%s" resolves to a private, loopback, link-local, or reserved IP address.', $field));
				}
				if (null === $pinnedIp) {
					$pinnedIp = $ip;
				}
			}
		}

		return [
			'url' => $trimmed,
			'host' => $host,
			'resolvedIp' => $pinnedIp,
		];
	}

	private static function isPublicIp(string $ip): bool
	{
		$normalized = strtolower(trim($ip));
		if ('' === $normalized) {
			return false;
		}

		$packed = @inet_pton($normalized);
		if (false === $packed) {
			return false;
		}

		if (16 === strlen($packed)) {
			// Reject special IPv6 transition/translation/discard prefixes:
			// 64:ff9b::/96 (NAT64 well-known), 64:ff9b:1::/48 (NAT64 local),
			// 2002::/16 (6to4), 100::/64 (discard-only).
			if (
				"\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00" === substr($packed, 0, 12) ||
				"\x00\x64\xff\x9b\x00\x01" === substr($packed, 0, 6) ||
				"\x20\x02" === substr($packed, 0, 2) ||
				"\x01\x00\x00\x00\x00\x00\x00\x00" === substr($packed, 0, 8)
			) {
				return false;
			}

			// Extract embedded IPv4 from ::ffff:0:0/96 (mapped) or ::ffff:0:0:0/96 (translated).
			if (
				"\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" === substr($packed, 0, 12) ||
				"\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff\x00\x00" === substr($packed, 0, 12)
			) {
				$ipv4Bytes = substr($packed, 12, 4);
				$ipv4 = inet_ntop($ipv4Bytes);
				if (false === $ipv4) {
					return false;
				}
				$normalized = $ipv4;
				$packed = $ipv4Bytes;
			}
		}

		if (4 === strlen($packed)) {
			$unpacked = unpack('N', $packed);
			if (false === $unpacked || !isset($unpacked[1])) {
				return false;
			}
			$ipLong = (int) $unpacked[1];
			if (($ipLong & 0xFFC00000) === 0x64400000) {
				return false;
			}
		}

		return false !== filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
	}

	private static function nonEmptyString(mixed $value): ?string
	{
		if (!is_string($value)) {
			return null;
		}
		$trimmed = trim($value);

		return '' !== $trimmed ? $trimmed : null;
	}
}

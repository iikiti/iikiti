<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Resolver;

use iikiti\CMS\Registry\ApplicationRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Application-level GeoIP configuration resolved from Application settings
 * with environment-variable precedence and consumer-mode safe fallback.
 *
 * Security default: `headerPriority` defaults to `[]` (explicit opt-in to the
 * edge CDN header set actually injected and stripped by the deployment proxy)
 * so untrusted client headers behind generic reverse proxies cannot spoof geo.
 */
final class GeoAppSettings implements ResetInterface
{
	public const string ORDER_HEADERS_FIRST = 'headers_first';
	public const string ORDER_MMDB_FIRST = 'mmdb_first';
	public const string ORDER_HEADERS_ONLY = 'headers_only';
	public const string ORDER_MMDB_ONLY = 'mmdb_only';

	/** @var list<string> */
	public const array VALID_ORDERS = [
		self::ORDER_HEADERS_FIRST,
		self::ORDER_MMDB_FIRST,
		self::ORDER_HEADERS_ONLY,
		self::ORDER_MMDB_ONLY,
	];

	/** @var list<string> */
	public const array VALID_HEADER_PROVIDERS = [
		'cloudflare',
		'cloudfront',
		'fastly',
		'generic',
	];

	/** @var array{mmdbPath: ?string, mmdbFromEnv: bool, providerOrder: string, headerPriority: list<string>, trustHeadersEnv: bool, defaultCountry: ?string, defaultRegion: ?string}|null */
	private ?array $memoized = null;

	public function __construct(
		private readonly ?ApplicationRegistry $applications = null,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'api',
	) {
	}

	/**
	 * @return array{mmdbPath: ?string, mmdbFromEnv: bool, providerOrder: string, headerPriority: list<string>, trustHeadersEnv: bool, defaultCountry: ?string, defaultRegion: ?string}
	 */
	public function get(): array
	{
		if (null !== $this->memoized) {
			return $this->memoized;
		}

		$appConfig = [];
		if ('consumer' !== $this->applicationRole && null !== $this->applications) {
			try {
				if ($this->applications->hasCurrentApplication()) {
					$raw = $this->applications->getCurrent()->getConfiguration()->get('geo_routing');
					if (is_array($raw)) {
						$appConfig = $raw;
					}
				}
			} catch (\Throwable) {
				// CLI or site-less contexts fall back to environment variables.
			}
		}

		$envMmdb = $this->env('GEO_ROUTING_MMDB_PATH');
		$configMmdb = is_string($appConfig['mmdbPath'] ?? null) && '' !== trim($appConfig['mmdbPath']) ? trim($appConfig['mmdbPath']) : null;

		$envOrder = $this->env('GEO_ROUTING_PROVIDER_ORDER');
		$configOrder = is_string($appConfig['providerOrder'] ?? null) ? strtolower(trim($appConfig['providerOrder'])) : '';
		$order = null !== $envOrder && in_array(strtolower($envOrder), self::VALID_ORDERS, true) ?
			strtolower($envOrder) :
			(in_array($configOrder, self::VALID_ORDERS, true) ? $configOrder : self::ORDER_MMDB_FIRST);

		// Default to empty list: deployments must explicitly opt in to the CDN
		// provider whose headers are injected and stripped at the network edge.
		$headerPriority = [];
		$envHeaderPriority = $this->env('GEO_ROUTING_HEADER_PRIORITY');
		if (null !== $envHeaderPriority) {
			$headerPriority = $this->filterProviders(explode(',', $envHeaderPriority));
		} elseif (isset($appConfig['headerPriority']) && is_array($appConfig['headerPriority'])) {
			$headerPriority = $this->filterProviders($appConfig['headerPriority']);
		}

		$defaultCountry = $this->normalizeCode($this->env('GEO_ROUTING_DEFAULT_COUNTRY'), 2);
		$defaultRegion = $this->normalizeCode($this->env('GEO_ROUTING_DEFAULT_REGION'), 10);

		return $this->memoized = [
			'mmdbPath' => $envMmdb ?? $configMmdb,
			'mmdbFromEnv' => null !== $envMmdb,
			'providerOrder' => $order,
			'headerPriority' => $headerPriority,
			'trustHeadersEnv' => '1' === $this->env('GEO_ROUTING_TRUST_HEADERS'),
			'defaultCountry' => $defaultCountry,
			'defaultRegion' => $defaultRegion,
		];
	}

	public function getMmdbPath(): ?string
	{
		return $this->get()['mmdbPath'];
	}

	public function isMmdbFromEnv(): bool
	{
		return $this->get()['mmdbFromEnv'];
	}

	public function getProviderOrder(): string
	{
		return $this->get()['providerOrder'];
	}

	/** @return list<string> */
	public function getHeaderPriority(): array
	{
		return $this->get()['headerPriority'];
	}

	public function shouldTrustHeadersFromEnv(): bool
	{
		return $this->get()['trustHeadersEnv'];
	}

	public function getDefaultCountry(): ?string
	{
		return $this->get()['defaultCountry'];
	}

	public function getDefaultRegion(): ?string
	{
		return $this->get()['defaultRegion'];
	}

	/**
	 * @return array{mmdbPath: ?string, providerOrder: string, headerPriority: list<string>, trustHeadersEnv: bool}
	 */
	public function toPublicArray(): array
	{
		$cfg = $this->get();

		return [
			'mmdbPath' => $cfg['mmdbPath'],
			'providerOrder' => $cfg['providerOrder'],
			'headerPriority' => $cfg['headerPriority'],
			'trustHeadersEnv' => $cfg['trustHeadersEnv'],
		];
	}

	public function reset(): void
	{
		$this->memoized = null;
	}

	/**
	 * @param array<mixed> $raw
	 *
	 * @return list<string>
	 */
	private function filterProviders(array $raw): array
	{
		$filtered = [];
		foreach ($raw as $provider) {
			if (!is_string($provider)) {
				continue;
			}
			$key = strtolower(trim($provider));
			if (in_array($key, self::VALID_HEADER_PROVIDERS, true) && !in_array($key, $filtered, true)) {
				$filtered[] = $key;
			}
		}

		return $filtered;
	}

	private function env(string $key): ?string
	{
		$val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
		if (!is_string($val) || '' === trim($val)) {
			return null;
		}

		return trim($val);
	}

	private function normalizeCode(?string $value, int $maxLength): ?string
	{
		if (null === $value) {
			return null;
		}
		$upper = strtoupper(trim($value));
		if ('' === $upper || strlen($upper) > $maxLength) {
			return null;
		}

		return $upper;
	}
}

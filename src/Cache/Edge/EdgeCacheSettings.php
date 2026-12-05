<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

use iikiti\CMS\Entity\Object\Site;

/**
 * Per-site edge/CDN caching settings stored in Site configuration JSON under 'edge_cache'.
 */
final readonly class EdgeCacheSettings
{
	public const string CONFIG_KEY = 'edge_cache';
	public const int DEFAULT_S_MAX_AGE = 300;
	public const int DEFAULT_STALE_WHILE_REVALIDATE = 60;
	public const int DEFAULT_STALE_IF_ERROR = 300;
	public const int MAX_TTL_SECONDS = 86400;

	/**
	 * @param list<array{provider:string,enabled:bool,config:array<string,mixed>}> $purgers
	 */
	public function __construct(
		public bool $enabled = false,
		public int $sMaxAge = self::DEFAULT_S_MAX_AGE,
		public int $staleWhileRevalidate = self::DEFAULT_STALE_WHILE_REVALIDATE,
		public int $staleIfError = self::DEFAULT_STALE_IF_ERROR,
		public bool $requireCspNonce = false,
		public array $purgers = [],
	) {
	}

	public static function secretKey(string $provider): string
	{
		return 'edge_cache.purger.'.$provider;
	}

	public static function fromSite(?Site $site): self
	{
		if (null === $site) {
			return new self();
		}

		$raw = $site->getConfiguration()->get(self::CONFIG_KEY);
		if (!is_array($raw)) {
			return new self();
		}

		return self::fromArray($raw);
	}

	/** @param array<string,mixed> $raw */
	public static function fromArray(array $raw): self
	{
		$enabled = true === ($raw['enabled'] ?? false);
		$sMaxAge = self::clampInt($raw['sMaxAge'] ?? self::DEFAULT_S_MAX_AGE, 1, self::MAX_TTL_SECONDS, self::DEFAULT_S_MAX_AGE);
		$swr = self::clampInt($raw['staleWhileRevalidate'] ?? self::DEFAULT_STALE_WHILE_REVALIDATE, 0, self::MAX_TTL_SECONDS, self::DEFAULT_STALE_WHILE_REVALIDATE);
		$sie = self::clampInt($raw['staleIfError'] ?? self::DEFAULT_STALE_IF_ERROR, 0, self::MAX_TTL_SECONDS, self::DEFAULT_STALE_IF_ERROR);
		$requireCspNonce = true === ($raw['requireCspNonce'] ?? false);

		$purgers = [];
		$rawPurgers = $raw['purgers'] ?? [];
		if (is_array($rawPurgers)) {
			foreach ($rawPurgers as $entry) {
				if (!is_array($entry) || !is_string($entry['provider'] ?? null) || '' === trim($entry['provider'])) {
					continue;
				}
				$purgers[] = [
					'provider' => trim($entry['provider']),
					'enabled' => true === ($entry['enabled'] ?? true),
					'config' => is_array($entry['config'] ?? null) ? $entry['config'] : [],
				];
			}
		}

		return new self($enabled, $sMaxAge, $swr, $sie, $requireCspNonce, $purgers);
	}

	public function applyToSite(Site $site): void
	{
		$site->getConfiguration()->set(self::CONFIG_KEY, $this->toArray());
	}

	/**
	 * @return list<array{provider:string,enabled:bool,config:array<string,mixed>}>
	 */
	public function enabledPurgers(): array
	{
		return array_values(array_filter(
			$this->purgers,
			static fn (array $entry): bool => $entry['enabled'],
		));
	}

	/**
	 * @return array{
	 *   enabled:bool,
	 *   sMaxAge:int,
	 *   staleWhileRevalidate:int,
	 *   staleIfError:int,
	 *   requireCspNonce:bool,
	 *   purgers:list<array{provider:string,enabled:bool,config:array<string,mixed>}>
	 * }
	 */
	public function toArray(): array
	{
		return [
			'enabled' => $this->enabled,
			'sMaxAge' => $this->sMaxAge,
			'staleWhileRevalidate' => $this->staleWhileRevalidate,
			'staleIfError' => $this->staleIfError,
			'requireCspNonce' => $this->requireCspNonce,
			'purgers' => $this->purgers,
		];
	}

	private static function clampInt(mixed $value, int $min, int $max, int $default): int
	{
		if (!is_int($value)) {
			return $default;
		}

		return max($min, min($max, $value));
	}
}

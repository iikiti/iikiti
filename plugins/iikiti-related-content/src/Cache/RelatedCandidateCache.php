<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Cache;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidate;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Explicit generation-keyed cache for viewer-independent candidate lists on the
 * `cache.database` pool (follows the ObjectsQuerySource pattern).
 *
 * Intentionally avoids `DatabaseCacheManager::cacheResult()` because the default
 * `doctrine_result_cache` strategy is a no-op and `generateCacheKey()` strips `options`.
 */
final readonly class RelatedCandidateCache
{
	public const OVERFETCH_LIMIT = 60;
	private const DEFAULT_TTL_SECONDS = 300;
	private const KEY_PREFIX = 'iikiti_related_cand_';

	/** @var list<string> */
	private const DEPENDENCY_CLASSES = [
		DbObject::class,
		ObjectProperty::class,
		RelatedContentLinkGenerationMarker::class,
		RelatedTermRuleGenerationMarker::class,
		CoPurchasePairGenerationMarker::class,
		EmbeddingsGenerationMarker::class,
	];

	public function __construct(
		#[Autowire(service: 'cache.database')]
		private CacheItemPoolInterface $cachePool,
		private DatabaseCacheManager $cacheManager,
		private int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
	) {
	}

	/**
	 * @param list<string> $allowedTypes
	 * @param list<string> $providerKeys
	 */
	public function buildKey(
		int $siteId,
		string $sourceType,
		int $sourceId,
		RelationKind $kind,
		array $allowedTypes,
		array $providerKeys,
	): string {
		$sortedTypes = array_values(array_unique(array_map('strtolower', $allowedTypes)));
		sort($sortedTypes);
		$sortedProviders = array_values(array_unique($providerKeys));
		sort($sortedProviders);

		$generations = [];
		foreach (self::DEPENDENCY_CLASSES as $class) {
			$generations[$class] = $this->cacheManager->getGeneration($class);
		}
		ksort($generations);

		$payload = implode('|', [
			(string) $siteId,
			'live', // Candidates are always computed under runLiveOnly()
			strtolower($sourceType).':'.$sourceId,
			$kind->value,
			hash('sha256', implode(',', $sortedTypes)),
			hash('sha256', implode(',', $sortedProviders)),
			hash('sha256', json_encode($generations, JSON_THROW_ON_ERROR)),
		]);

		return self::KEY_PREFIX.hash('sha256', $payload);
	}

	/**
	 * @return list<RelatedCandidate>|null Null on cache miss or malformed payload
	 */
	public function get(string $key): ?array
	{
		try {
			$item = $this->cachePool->getItem($key);
			if (!$item->isHit()) {
				return null;
			}
			$raw = $item->get();
			if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::OVERFETCH_LIMIT) {
				return null;
			}

			$candidates = [];
			foreach ($raw as $entry) {
				$candidate = RelatedCandidate::fromCacheArray($entry);
				if (null === $candidate) {
					return null;
				}
				$candidates[] = $candidate;
			}

			return $candidates;
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * @param list<RelatedCandidate> $candidates
	 */
	public function set(string $key, array $candidates): void
	{
		try {
			$bounded = array_slice($candidates, 0, self::OVERFETCH_LIMIT);
			$payload = array_map(
				static fn (RelatedCandidate $c): array => $c->toCacheArray(),
				$bounded,
			);
			$item = $this->cachePool->getItem($key);
			$item->set($payload);
			$item->expiresAfter(max(1, $this->ttlSeconds));
			$this->cachePool->save($item);
		} catch (\Throwable) {
			// Best-effort cache write; read path fails closed and recomputes.
		}
	}

	public function getTtlSeconds(): int
	{
		return max(1, $this->ttlSeconds);
	}
}

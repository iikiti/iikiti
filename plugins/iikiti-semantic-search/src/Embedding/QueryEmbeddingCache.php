<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Embedding;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Caches query embedding vectors per `(provider, model, dimensions, query)`
 * so pagination and repeated searches do not issue redundant API calls.
 */
final class QueryEmbeddingCache
{
	private const TTL_SECONDS = 900;

	public function __construct(
		private readonly EmbeddingProviderRegistry $providers,
		private readonly ?CacheInterface $cache = null,
	) {
	}

	/**
	 * @return list<float>
	 */
	public function getQueryEmbedding(string $query, SemanticSearchConfig $config): array
	{
		$normalizedQuery = trim(preg_replace('/\s+/u', ' ', $query) ?? $query);
		$provider = $this->providers->resolve($config->provider);

		if (null === $this->cache) {
			return $provider->embedTexts([$normalizedQuery], $config, EmbeddingPurpose::Query)[0];
		}

		$key = 'semantic_search_qvec_'.hash('sha256', implode('|', [
			$config->provider,
			$config->resolvedEndpoint(),
			$config->model,
			(string) $config->dimensions,
			$normalizedQuery,
		]));

		/** @var list<float> $vector */
		$vector = $this->cache->get($key, static function (ItemInterface $item) use ($provider, $normalizedQuery, $config): array {
			$item->expiresAfter(self::TTL_SECONDS);

			return $provider->embedTexts([$normalizedQuery], $config, EmbeddingPurpose::Query)[0];
		});

		return $vector;
	}
}

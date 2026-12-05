<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

/**
 * Contract implemented by pluggable CDN/edge cache purgers.
 */
interface CdnPurgerInterface
{
	/** @param array<string,mixed> $config */
	public function tagHeaderFormat(array $config = []): CacheTagHeaderFormat;

	public function maxTagsPerRequest(): int;

	/**
	 * Validates and normalizes non-secret provider configuration.
	 *
	 * @param array<string,mixed> $config
	 *
	 * @return array<string,mixed>
	 *
	 * @throws \InvalidArgumentException when configuration is invalid
	 */
	public function validateConfig(array $config): array;

	/**
	 * @param list<string> $tags
	 */
	public function purgeTags(PurgeContext $context, array $tags): PurgeResult;

	/**
	 * @param list<string> $urls
	 */
	public function purgeUrls(PurgeContext $context, array $urls): PurgeResult;

	public function purgeAll(PurgeContext $context): PurgeResult;

	public function testConnection(PurgeContext $context): PurgeResult;
}

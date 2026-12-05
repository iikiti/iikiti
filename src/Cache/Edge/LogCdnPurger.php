<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

use iikiti\CMS\Cache\Edge\Attribute\AsCdnPurger;
use Psr\Log\LoggerInterface;

/**
 * Development / dry-run CDN purger that logs purge operations without making network calls.
 */
#[AsCdnPurger('log')]
final readonly class LogCdnPurger implements CdnPurgerInterface
{
	public function __construct(
		private ?LoggerInterface $logger = null,
	) {
	}

	public function tagHeaderFormat(array $config = []): CacheTagHeaderFormat
	{
		$raw = $config['headerFormat'] ?? null;

		return is_string($raw) ? (CacheTagHeaderFormat::tryFrom($raw) ?? CacheTagHeaderFormat::CacheTag) : CacheTagHeaderFormat::CacheTag;
	}

	public function maxTagsPerRequest(): int
	{
		return 100;
	}

	public function validateConfig(array $config): array
	{
		$format = $config['headerFormat'] ?? CacheTagHeaderFormat::CacheTag->value;
		if (!is_string($format) || null === CacheTagHeaderFormat::tryFrom($format)) {
			throw new \InvalidArgumentException('Invalid headerFormat for log purger.');
		}

		return ['headerFormat' => $format];
	}

	public function purgeTags(PurgeContext $context, array $tags): PurgeResult
	{
		$this->logger?->info('CDN log purger: purgeTags', [
			'site_id' => $context->site->getId(),
			'tag_count' => count($tags),
			'tags' => $tags,
		]);

		return PurgeResult::ok('log', count($tags));
	}

	public function purgeUrls(PurgeContext $context, array $urls): PurgeResult
	{
		$this->logger?->info('CDN log purger: purgeUrls', [
			'site_id' => $context->site->getId(),
			'url_count' => count($urls),
			'urls' => $urls,
		]);

		return PurgeResult::ok('log', count($urls));
	}

	public function purgeAll(PurgeContext $context): PurgeResult
	{
		$this->logger?->info('CDN log purger: purgeAll', [
			'site_id' => $context->site->getId(),
		]);

		return PurgeResult::ok('log', 1);
	}

	public function testConnection(PurgeContext $context): PurgeResult
	{
		return PurgeResult::ok('log', 0);
	}
}

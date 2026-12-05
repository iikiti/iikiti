<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Tag;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Canonical factory and validator for server-side and edge/CDN cache tags.
 */
final readonly class CacheTag
{
	public const string TAG_PATTERN = '/^[a-zA-Z0-9_.-]{1,128}$/D';
	private const string PREFIX_PATTERN = '/^[a-zA-Z0-9_.-]{0,32}$/D';
	private const string POSITIVE_ID_PATTERN = '/^[1-9][0-9]{0,18}$/D';
	private const string TYPE_PATTERN = '/^[a-zA-Z0-9_.-]{1,64}$/D';

	private string $prefix;

	public function __construct(
		#[Autowire('%iikiti_cache.edge_tag_prefix%')]
		?string $prefix = '',
	) {
		$normalized = trim((string) $prefix);
		if (1 !== preg_match(self::PREFIX_PATTERN, $normalized)) {
			throw new \InvalidArgumentException(sprintf('Invalid edge cache tag prefix "%s".', $normalized));
		}

		$this->prefix = $normalized;
	}

	public function getPrefix(): string
	{
		return $this->prefix;
	}

	public function object(int|string $id): string
	{
		$normalizedId = $this->normalizePositiveId($id, 'object');

		return $this->validateGenerated($this->prefix.'obj_'.$normalizedId);
	}

	public function site(int|string $siteId): string
	{
		$normalizedId = $this->normalizePositiveId($siteId, 'site');

		return $this->validateGenerated($this->prefix.'site_'.$normalizedId);
	}

	public function listing(int|string $siteId, string $contentType): string
	{
		$normalizedId = $this->normalizePositiveId($siteId, 'site');
		$normalizedType = strtolower(trim($contentType));
		if (1 !== preg_match(self::TYPE_PATTERN, $normalizedType)) {
			throw new \InvalidArgumentException(sprintf('Invalid cache tag content type "%s".', $contentType));
		}

		return $this->validateGenerated($this->prefix.'list_'.$normalizedId.'_'.$normalizedType);
	}

	public static function legacyReusableBlock(int|string $id): string
	{
		$stringId = trim((string) $id);
		if (1 !== preg_match(self::POSITIVE_ID_PATTERN, $stringId)) {
			throw new \InvalidArgumentException(sprintf('Invalid reusable block id "%s".', (string) $id));
		}

		return 'reusable_block_'.$stringId;
	}

	public static function isValid(string $tag): bool
	{
		return 1 === preg_match(self::TAG_PATTERN, $tag);
	}

	private function normalizePositiveId(int|string $id, string $kind): string
	{
		$stringId = trim((string) $id);
		if (1 !== preg_match(self::POSITIVE_ID_PATTERN, $stringId)) {
			throw new \InvalidArgumentException(sprintf('Invalid %s cache tag id "%s".', $kind, (string) $id));
		}

		return $stringId;
	}

	private function validateGenerated(string $tag): string
	{
		if (!self::isValid($tag)) {
			throw new \InvalidArgumentException(sprintf('Generated cache tag "%s" exceeds grammar limits.', $tag));
		}

		return $tag;
	}
}

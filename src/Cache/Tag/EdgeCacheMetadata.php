<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Tag;

/**
 * Immutable edge-caching dependency metadata for a rendered fragment or response.
 */
final readonly class EdgeCacheMetadata
{
	/**
	 * @param list<string> $tags
	 * @param list<string> $uncacheableReasons
	 */
	public function __construct(
		public array $tags,
		public bool $cacheable,
		public ?int $maxAge = null,
		public array $uncacheableReasons = [],
	) {
	}

	/**
	 * @return array{cacheable:bool,tags:list<string>,maxAge:?int}
	 */
	public function toArray(): array
	{
		return [
			'cacheable' => $this->cacheable,
			'tags' => $this->tags,
			'maxAge' => $this->maxAge,
		];
	}

	/**
	 * Fail-closed parser for serialized edge metadata crossing cache or HTTP boundaries.
	 */
	public static function fromArray(mixed $raw): self
	{
		if (!is_array($raw)) {
			return new self([], false, null, ['invalid-edge-metadata']);
		}

		$cacheable = true === ($raw['cacheable'] ?? null);
		$tags = [];
		$rawTags = $raw['tags'] ?? [];
		if (is_array($rawTags)) {
			$seen = [];
			foreach ($rawTags as $tag) {
				if (!is_string($tag)) {
					continue;
				}
				$tag = trim($tag);
				if (CacheTag::isValid($tag) && !isset($seen[$tag])) {
					$seen[$tag] = true;
					$tags[] = $tag;
				}
			}
		}

		$maxAge = null;
		if (array_key_exists('maxAge', $raw) && null !== $raw['maxAge']) {
			if (is_int($raw['maxAge']) && $raw['maxAge'] > 0) {
				$maxAge = $raw['maxAge'];
			} else {
				$cacheable = false;
			}
		}

		return new self(
			$tags,
			$cacheable,
			$maxAge,
			$cacheable ? [] : ['uncacheable-fragment'],
		);
	}
}

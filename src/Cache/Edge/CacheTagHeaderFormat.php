<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

/**
 * Supported edge/CDN cache-tag response header formats and per-format byte budgets.
 */
enum CacheTagHeaderFormat: string
{
	case CacheTag = 'cache_tag';
	case SurrogateKey = 'surrogate_key';
	case Xkey = 'xkey';
	case None = 'none';

	public function headerName(): ?string
	{
		return match ($this) {
			self::CacheTag => 'Cache-Tag',
			self::SurrogateKey => 'Surrogate-Key',
			self::Xkey => 'xkey',
			self::None => null,
		};
	}

	public function separator(): string
	{
		return match ($this) {
			self::CacheTag => ',',
			self::SurrogateKey, self::Xkey => ' ',
			self::None => '',
		};
	}

	public function maxBytes(): int
	{
		return match ($this) {
			self::SurrogateKey => 8192,
			self::CacheTag, self::Xkey => 4096,
			self::None => 0,
		};
	}

	public function controlHeaderName(): ?string
	{
		return match ($this) {
			self::SurrogateKey => 'Surrogate-Control',
			self::CacheTag, self::Xkey => 'CDN-Cache-Control',
			self::None => null,
		};
	}

	/**
	 * Formats tags within the header's byte budget, collapsing to the fallback
	 * site tag on overflow so the edge never serves stale content.
	 *
	 * @param list<string> $tags
	 */
	public function formatHeaderValue(array $tags, string $fallbackSiteTag): ?string
	{
		if (self::None === $this) {
			return null;
		}
		if ([] === $tags) {
			return $fallbackSiteTag;
		}

		$value = implode($this->separator(), $tags);
		if (strlen($value) > $this->maxBytes()) {
			return $fallbackSiteTag;
		}

		return $value;
	}
}

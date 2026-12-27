<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config;

/**
 * Stable reference to a config item across environments.
 * `siteKey` is `'global'` for global objects (`site_id = 0`) or the site UUID.
 */
final readonly class ConfigRef
{
	public const GLOBAL_SITE_KEY = 'global';

	public function __construct(
		public string $type,
		public string $key,
		public string $siteKey = self::GLOBAL_SITE_KEY,
	) {
	}

	public function id(): string
	{
		return sprintf('%s:%s:%s', $this->siteKey, $this->type, $this->key);
	}
}

<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

use iikiti\CMS\Entity\Object\Site;

/**
 * Execution context passed to a CDN purger.
 *
 * Secrets are resolved lazily via a closure so they are never serialized or
 * accidentally included in logs or debug dumps.
 */
final readonly class PurgeContext
{
	/**
	 * @param array<string,mixed>       $config
	 * @param \Closure():(?string)|null $secretResolver
	 */
	public function __construct(
		public Site $site,
		public array $config = [],
		private ?\Closure $secretResolver = null,
	) {
	}

	public function getSecret(): ?string
	{
		if (null === $this->secretResolver) {
			return null;
		}

		$secret = ($this->secretResolver)();

		return is_string($secret) && '' !== $secret ? $secret : null;
	}

	/**
	 * @return array{siteId:int|string|null,configKeys:list<string>,hasSecretResolver:bool}
	 */
	public function __debugInfo(): array
	{
		return [
			'siteId' => $this->site->getId(),
			'configKeys' => array_keys($this->config),
			'hasSecretResolver' => null !== $this->secretResolver,
		];
	}
}

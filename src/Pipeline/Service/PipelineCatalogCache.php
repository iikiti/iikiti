<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Service;

use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Service\DatabaseCacheManager;
use Symfony\Contracts\Service\ResetInterface;

final class PipelineCatalogCache implements ResetInterface
{
	/** @var array<string, mixed> */
	private array $inRequestCache = [];

	public function __construct(
		private readonly DatabaseCacheManager $cacheManager,
	) {
	}

	/**
	 * @template T
	 *
	 * @param callable(): T $loader
	 *
	 * @return T
	 */
	public function getForSite(int $siteId, string $key, callable $loader): mixed
	{
		$memoKey = sprintf('%d:%s', $siteId, $key);
		if (array_key_exists($memoKey, $this->inRequestCache)) {
			return $this->inRequestCache[$memoKey];
		}

		$value = $this->cacheManager->cacheResult(
			Pipeline::class,
			sprintf('s%d_%s', $siteId, hash('xxh128', $key)),
			static fn (): mixed => $loader(),
			['useCache' => true, 'siteId' => $siteId],
		);
		$this->inRequestCache[$memoKey] = $value;

		return $value;
	}

	public function invalidateAll(): void
	{
		$this->cacheManager->bumpGeneration(Pipeline::class);
		$this->inRequestCache = [];
	}

	public function reset(): void
	{
		$this->inRequestCache = [];
	}
}

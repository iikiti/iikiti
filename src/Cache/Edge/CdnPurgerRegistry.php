<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Registry of all tagged CDN purger providers.
 */
final readonly class CdnPurgerRegistry
{
	public function __construct(
		#[AutowireLocator('iikiti.cdn_purger', indexAttribute: 'name')]
		private ContainerInterface $purgers,
	) {
	}

	public function has(string $provider): bool
	{
		return $this->purgers->has($provider);
	}

	public function get(string $provider): CdnPurgerInterface
	{
		if (!$this->purgers->has($provider)) {
			throw new \InvalidArgumentException(sprintf('Unknown CDN purger provider "%s".', $provider));
		}

		$service = $this->purgers->get($provider);
		if (!$service instanceof CdnPurgerInterface) {
			throw new \RuntimeException(sprintf('CDN purger "%s" must implement %s.', $provider, CdnPurgerInterface::class));
		}

		return $service;
	}

	/** @return list<string> */
	public function listProviders(): array
	{
		if (method_exists($this->purgers, 'getProvidedServices')) {
			/** @var array<string,mixed> $services */
			$services = $this->purgers->getProvidedServices();
			$names = array_keys($services);
			sort($names);

			return $names;
		}

		return [];
	}
}

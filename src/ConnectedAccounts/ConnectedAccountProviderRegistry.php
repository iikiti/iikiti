<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class ConnectedAccountProviderRegistry
{
	/** @var array<string,ConnectedAccountProviderInterface> */
	private array $providers;

	/**
	 * @param iterable<ConnectedAccountProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.connected_account.provider')]
		iterable $providers,
	) {
		$map = [];
		foreach ($providers as $provider) {
			$map[$provider->getKey()] = $provider;
		}
		$this->providers = $map;
	}

	public function get(string $key): ConnectedAccountProviderInterface
	{
		return $this->providers[$key] ?? throw new \InvalidArgumentException(sprintf('Unknown connected account provider "%s".', $key));
	}

	public function has(string $key): bool
	{
		return isset($this->providers[$key]);
	}

	/** @return list<ConnectedAccountProviderInterface> */
	public function all(): array
	{
		return array_values($this->providers);
	}
}

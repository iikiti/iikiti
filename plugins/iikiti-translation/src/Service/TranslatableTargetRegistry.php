<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Service;

use iikiti\Extension\Translation\Contract\TranslatableTargetProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class TranslatableTargetRegistry
{
	/** @var array<string, TranslatableTargetProviderInterface> */
	private array $providers = [];

	/**
	 * @param iterable<TranslatableTargetProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.translation.target_provider')]
		iterable $providers = [],
	) {
		foreach ($providers as $provider) {
			$this->providers[$provider->getObjectType()] = $provider;
		}
	}

	public function get(string $objectType): ?TranslatableTargetProviderInterface
	{
		return $this->providers[$objectType] ?? null;
	}

	/**
	 * @return list<TranslatableTargetProviderInterface>
	 */
	public function all(): array
	{
		return array_values($this->providers);
	}

	/**
	 * @return list<string>
	 */
	public function types(): array
	{
		return array_keys($this->providers);
	}
}

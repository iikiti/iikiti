<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Aggregates registered {@see DynamicVariableProviderInterface} services.
 */
final class DynamicVariableRegistry
{
	/** @var array<string, DynamicVariableProviderInterface> */
	private array $providers = [];

	/**
	 * @param iterable<DynamicVariableProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.dynamic_variable_provider')]
		iterable $providers = [],
	) {
		foreach ($providers as $provider) {
			$ns = strtolower(trim($provider->getNamespace()));
			if ('' !== $ns && !isset($this->providers[$ns])) {
				$this->providers[$ns] = $provider;
			}
		}
	}

	public function getProvider(string $namespace): ?DynamicVariableProviderInterface
	{
		return $this->providers[strtolower(trim($namespace))] ?? null;
	}

	/**
	 * @return list<DynamicVariableDefinition>
	 */
	public function allDefinitions(?Site $site): array
	{
		$definitions = [];
		foreach ($this->providers as $provider) {
			try {
				foreach ($provider->definitionsForSite($site) as $definition) {
					$definitions[] = $definition;
				}
			} catch (\Throwable) {
				// A failing plugin provider must never break editor bootstrap.
			}
		}

		return $definitions;
	}
}

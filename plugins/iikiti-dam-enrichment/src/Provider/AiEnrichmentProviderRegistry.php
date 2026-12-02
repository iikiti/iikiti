<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Provider;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class AiEnrichmentProviderRegistry
{
	/**
	 * @param iterable<AiEnrichmentProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.dam_enrichment.provider')]
		private readonly iterable $providers = [],
	) {
	}

	public function resolve(string $providerKey): ?AiEnrichmentProviderInterface
	{
		foreach ($this->providers as $provider) {
			if ($provider->supportsProvider($providerKey)) {
				return $provider;
			}
		}

		return null;
	}
}

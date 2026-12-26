<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Merges all registered {@see ConsentBaselineProviderInterface} snapshots for a site.
 */
final readonly class ConsentBaselineResolver
{
	/**
	 * @param iterable<ConsentBaselineProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.consent.baseline_provider')]
		private iterable $providers = [],
	) {
	}

	public function resolveForSite(int $siteId): ConsentBaselineSnapshot
	{
		$snapshot = ConsentBaselineSnapshot::empty();
		foreach ($this->providers as $provider) {
			$snapshot = $snapshot->merge($provider->provideForSite($siteId));
		}

		return $snapshot;
	}
}

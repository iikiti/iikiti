<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision\Target;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Looks up the revision target provider for a target type (core and plugin providers). */
final class RevisionTargetRegistry
{
	/**
	 * Providers are iterated lazily on every lookup so that providers with heavier dependencies are only
	 * instantiated when needed.
	 *
	 * @param iterable<RevisionTargetProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.cms.revision_target')]
		private readonly iterable $providers = [],
	) {
	}

	public function get(string $type): ?RevisionTargetProviderInterface
	{
		foreach ($this->providers as $provider) {
			if ($provider->supports($type)) {
				return $provider;
			}
		}

		return null;
	}

	/** @return list<string> types currently available (e.g. excludes site_home while its owning plugin is off) */
	public function types(): array
	{
		$types = [];
		foreach ($this->providers as $provider) {
			if ($provider->supports($provider->type())) {
				$types[] = $provider->type();
			}
		}

		return $types;
	}

	/** @return list<string> every type any registered provider can ever own, regardless of availability (history outlives plugin state) */
	public function knownTypes(): array
	{
		$types = [];
		foreach ($this->providers as $provider) {
			$types[$provider->type()] = $provider->type();
		}

		return array_values($types);
	}
}

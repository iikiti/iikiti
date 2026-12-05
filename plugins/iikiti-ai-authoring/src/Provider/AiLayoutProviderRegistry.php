<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Provider;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class AiLayoutProviderRegistry
{
	/** @var list<AiLayoutProviderInterface> */
	private readonly array $providers;

	/**
	 * @param iterable<AiLayoutProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.ai_authoring.provider')]
		iterable $providers,
	) {
		$list = [];
		foreach ($providers as $provider) {
			$list[] = $provider;
		}
		$this->providers = $list;
	}

	public function get(string $provider): AiLayoutProviderInterface
	{
		$normalized = strtolower(trim($provider));
		foreach ($this->providers as $candidate) {
			if ($candidate->supportsProvider($normalized)) {
				return $candidate;
			}
		}

		throw new \InvalidArgumentException(sprintf('No AI authoring provider registered for "%s".', $provider));
	}
}

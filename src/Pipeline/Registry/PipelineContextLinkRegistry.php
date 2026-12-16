<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Registry;

use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class PipelineContextLinkRegistry
{
	/**
	 * @param iterable<PipelineContextLinkProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.pipeline.context_link_provider')]
		private readonly iterable $providers = [],
	) {
	}

	/**
	 * @return array{label: string, path: string}|null
	 */
	public function resolve(int $siteId, ?string $contextType, ?string $contextId): ?array
	{
		if (null === $contextType || null === $contextId || '' === $contextType || '' === $contextId) {
			return null;
		}

		foreach ($this->providers as $provider) {
			if (!$provider->supports($contextType)) {
				continue;
			}
			$link = $provider->resolveLink($siteId, $contextType, $contextId);
			if (null !== $link) {
				return $link;
			}
		}

		return null;
	}
}

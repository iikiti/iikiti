<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;

final class BopisPipelineContextLinkProvider implements PipelineContextLinkProviderInterface
{
	#[\Override]
	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['bopis_pickup', 'pos_terminal', 'bopis_location'], true);
	}

	/**
	 * @return array{label: string, path: string}
	 */
	#[\Override]
	public function resolveLink(int $siteId, string $contextType, string $contextId): array
	{
		return match ($contextType) {
			'pos_terminal' => ['label' => 'Open Tablet POS', 'path' => '/ecommerce/bopis?tab=pos'],
			'bopis_location' => ['label' => 'Open Pickup Locations', 'path' => '/ecommerce/bopis?tab=locations'],
			default => ['label' => 'Open BOPIS Pickup Queue', 'path' => '/ecommerce/bopis?tab=pickups'],
		};
	}
}

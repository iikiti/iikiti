<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;

final class SubscriptionsPipelineContextLinkProvider implements PipelineContextLinkProviderInterface
{
	public function supports(string $contextType): bool
	{
		return 'subscription_dunning_schedule' === $contextType;
	}

	/**
	 * @return array{label: string, path: string}
	 */
	public function resolveLink(int $siteId, string $contextType, string $contextId): array
	{
		return [
			'label' => 'Open Subscription Dunning Settings',
			'path' => '/ecommerce/subscriptions?tab=dunning',
		];
	}
}

<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider\Delivery;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\Delivery\DeliverySiteResource;
use iikiti\CMS\Value\LocaleTag;

/**
 * @implements ProviderInterface<DeliverySiteResource>
 */
final readonly class DeliverySiteProvider implements ProviderInterface
{
	public function __construct(
		private DeliveryRequestContext $deliveryContext,
	) {
	}

	public function provide(Operation $operation, array $uriVariables = [], array $context = []): DeliverySiteResource
	{
		$site = $this->deliveryContext->requireSite();
		$this->deliveryContext->markEdgeCandidateIfAnonymousRest();

		$locales = array_map(
			static fn (LocaleTag $tag): string => $tag->getTag(),
			$site->getSupportedContentLocales() ?? [],
		);

		$rawTitle = $site->getProperties()->get('title')?->getValue();

		return new DeliverySiteResource(
			id: (string) ($site->getId() ?? ''),
			name: is_string($rawTitle) ? $rawTitle : '',
			defaultLocale: $site->getDefaultLocale()?->getTag(),
			locales: $locales,
		);
	}
}

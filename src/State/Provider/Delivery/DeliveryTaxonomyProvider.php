<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider\Delivery;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\Delivery\DeliveryTaxonomyResource;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Repository\Object\TaxonomyRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProviderInterface<DeliveryTaxonomyResource>
 */
final readonly class DeliveryTaxonomyProvider implements ProviderInterface
{
	public function __construct(
		private DeliveryRequestContext $deliveryContext,
		private TaxonomyRepository $taxonomies,
	) {
	}

	/** @return DeliveryTaxonomyResource|list<DeliveryTaxonomyResource> */
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): DeliveryTaxonomyResource|array
	{
		$site = $this->deliveryContext->requireSite();
		$this->deliveryContext->markEdgeCandidateIfAnonymousRest();
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId > 0) {
			$this->deliveryContext->cacheTags()->addListing($siteId, 'term');
		}

		$candidates = array_merge(
			$this->taxonomies->findBy(['site' => (string) $siteId], null, 50, null, ['filterBySite' => false]),
			$siteId > 0 ? $this->taxonomies->findBy(['site' => '0'], null, 50, null, ['filterBySite' => false]) : [],
		);

		if ($operation instanceof CollectionOperationInterface) {
			$items = [];
			foreach ($candidates as $taxonomy) {
				$items[] = $this->toResource($taxonomy);
			}

			return $items;
		}

		$slug = $uriVariables['slug'] ?? null;
		if (!is_string($slug) || '' === trim($slug)) {
			throw new NotFoundHttpException('Taxonomy not found.');
		}

		foreach ($candidates as $taxonomy) {
			if ($taxonomy->getSlug() === $slug) {
				return $this->toResource($taxonomy);
			}
		}

		throw new NotFoundHttpException('Taxonomy not found.');
	}

	private function toResource(Taxonomy $taxonomy): DeliveryTaxonomyResource
	{
		if (null !== $taxonomy->getId()) {
			$this->deliveryContext->cacheTags()->addObject($taxonomy->getId());
		}

		return new DeliveryTaxonomyResource(
			slug: $taxonomy->getSlug() ?? '',
			id: (string) ($taxonomy->getId() ?? ''),
			name: $taxonomy->getLabel(),
			terms: [],
		);
	}
}

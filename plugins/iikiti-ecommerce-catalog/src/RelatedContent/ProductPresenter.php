<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\RelatedContent;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCatalog\Entity\Product;
use iikiti\Extension\RelatedContent\Contract\RelatedItemPresenterInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedItemView;
use iikiti\Extension\RelatedContent\Service\PropertyTextHelper;

/**
 * Optional presenter for ecommerce `Product` objects.
 * Runtime-gated on both `iikiti-ecommerce-catalog` and `iikiti-related-content`.
 */
final readonly class ProductPresenter implements RelatedItemPresenterInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
	) {
	}

	#[\Override]
	public function supports(string $objectType): bool
	{
		return 'product' === strtolower(trim($objectType));
	}

	#[\Override]
	public function isEligible(DbObject $object): bool
	{
		if (!$object instanceof Product) {
			return false;
		}
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site ||
			!$this->activationChecker->isActiveForSite('iikiti-ecommerce-catalog', $site) ||
			!$this->activationChecker->isActiveForSite('iikiti-related-content', $site)
		) {
			return false;
		}

		$slug = $object->getSlug();
		$minPrice = $object->getMinPriceMinor();

		return is_string($slug) && '' !== trim($slug) && null !== $minPrice && $minPrice >= 0;
	}

	#[\Override]
	public function presentMany(array $objects): array
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$basePath = '/products';
		if (null !== $site) {
			$configured = PropertyTextHelper::readString($site, 'ecommerce_products_base_path');
			if (null !== $configured) {
				$basePath = '/'.trim($configured, '/');
			}
		}

		$views = [];
		foreach ($objects as $object) {
			if (!$object instanceof Product) {
				continue;
			}
			$id = (int) ($object->getId() ?? 0);
			if ($id <= 0) {
				continue;
			}
			$title = PropertyTextHelper::readString($object, 'title')
				?? $object->getSlug()
				?? sprintf('Product #%d', $id);
			$excerpt = PropertyTextHelper::readString($object, 'short_description')
				?? PropertyTextHelper::readString($object, 'description')
				?? '';
			$slug = $object->getSlug() ?? (string) $id;

			$views[$id] = new RelatedItemView(
				id: $id,
				type: 'product',
				title: mb_substr($title, 0, 200),
				url: $basePath.'/'.rawurlencode($slug),
				imageAssetId: $object->getFeaturedAssetId(),
				excerpt: mb_substr(trim(strip_tags($excerpt)), 0, 300),
				meta: [
					'minPriceMinor' => $object->getMinPriceMinor(),
					'maxPriceMinor' => $object->getMaxPriceMinor(),
					'currency' => $object->getBaseCurrency(),
				],
			);
		}

		return $views;
	}
}

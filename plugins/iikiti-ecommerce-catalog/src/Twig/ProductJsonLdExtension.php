<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Twig;

use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCatalog\Service\ProductJsonLdBuilder;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ProductJsonLdExtension extends AbstractExtension
{
	public function __construct(
		private readonly ProductJsonLdBuilder $builder,
		private readonly ?StoreSettingsRepository $settingsRepository = null,
		private readonly ?Security $security = null,
	) {
	}

	/** @return list<TwigFunction> */
	#[\Override]
	public function getFunctions(): array
	{
		return [
			new TwigFunction('iikiti_product_jsonld', [$this, 'renderJsonLd'], ['is_safe' => ['html']]),
		];
	}

	/**
	 * @param array<string, mixed>       $product
	 * @param list<array<string, mixed>> $variants
	 */
	public function renderJsonLd(array $product, array $variants = []): string
	{
		$productId = is_int($product['id'] ?? null) ? $product['id'] : 0;
		if ($productId <= 0 || !SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return '';
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			return '';
		}

		$isAuthenticated = null !== $this->security?->getUser();
		$settings = $this->settingsRepository?->findForSite($siteId);
		$hidePrices = !$isAuthenticated && true === $settings?->isHidePricesFromGuests();

		$schema = $this->builder->build($siteId, $productId, $product, $variants, $hidePrices);

		return '<script type="application/ld+json">'.$this->builder->encode($schema).'</script>';
	}
}

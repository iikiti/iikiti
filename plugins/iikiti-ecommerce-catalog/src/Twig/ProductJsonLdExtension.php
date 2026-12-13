<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Twig;

use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCatalog\Service\ProductJsonLdBuilder;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ProductJsonLdExtension extends AbstractExtension
{
	public function __construct(
		private readonly ProductJsonLdBuilder $builder,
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

		$schema = $this->builder->build($siteId, $productId, $product, $variants);

		return '<script type="application/ld+json">'.$this->builder->encode($schema).'</script>';
	}
}

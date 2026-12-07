<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Controller\Admin;

use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCatalog\EcommerceCatalogBundle;
use iikiti\Extension\EcommerceCatalog\Entity\Product;
use iikiti\Extension\EcommerceCatalog\Repository\ProductRepository;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceCatalogBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/products')]
final class ProductAdminController extends AbstractController
{
	public function __construct(
		private readonly ProductRepository $productRepository,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_products_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<Product> $products */
		$products = $this->productRepository->findBy(['site' => $siteId], ['id' => 'DESC'], 100);

		return $this->json(array_map(static fn (Product $p): array => [
			'id' => $p->getId(),
			'slug' => $p->getSlug() ?? '',
			'productKind' => $p->getProductKind(),
			'taxCategoryCode' => $p->getTaxCategoryCode(),
		], $products));
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return $siteId;
	}
}

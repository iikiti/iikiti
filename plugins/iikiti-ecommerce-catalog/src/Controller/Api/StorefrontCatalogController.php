<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCatalog\EcommerceCatalogBundle;
use iikiti\Extension\EcommerceCatalog\Entity\Product;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;
use iikiti\Extension\EcommerceCatalog\Repository\ProductRepository;
use iikiti\Extension\EcommerceCore\Contract\ContextAwarePriceResolverInterface;
use iikiti\Extension\EcommerceCore\Contract\LineItemPricingContext;
use iikiti\Extension\EcommerceCore\Contract\PriceResolverInterface;
use iikiti\Extension\EcommerceCore\Entity\Currency;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommerceCore\Service\CustomerPricingContextResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceCatalogBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1')]
final class StorefrontCatalogController extends AbstractController
{
	/** @var list<PriceResolverInterface> */
	private array $priceResolvers = [];

	/** @var list<ContextAwarePriceResolverInterface> */
	private array $contextualPriceResolvers = [];

	/**
	 * @param iterable<PriceResolverInterface>             $priceResolvers
	 * @param iterable<ContextAwarePriceResolverInterface> $contextualPriceResolvers
	 */
	public function __construct(
		private readonly ProductRepository $productRepository,
		private readonly EntityManagerInterface $entityManager,
		private readonly PublishedContentContext $publishedContentContext,
		#[AutowireIterator('iikiti.ecommerce.price_resolver')]
		iterable $priceResolvers,
		private readonly ?CustomerPricingContextResolver $pricingContextResolver = null,
		private readonly ?StoreSettingsRepository $settingsRepository = null,
		#[AutowireIterator('iikiti.ecommerce.context_aware_price_resolver')]
		iterable $contextualPriceResolvers = [],
	) {
		foreach ($priceResolvers as $resolver) {
			$this->priceResolvers[] = $resolver;
		}
		usort($this->priceResolvers, static fn (PriceResolverInterface $a, PriceResolverInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($contextualPriceResolvers as $ctxResolver) {
			$this->contextualPriceResolvers[] = $ctxResolver;
		}
		usort($this->contextualPriceResolvers, static fn (ContextAwarePriceResolverInterface $a, ContextAwarePriceResolverInterface $b): int => $b->getPriority() <=> $a->getPriority());
	}

	#[Route('/products', name: 'api_ecommerce_v1_products_list', methods: ['GET'])]
	public function listProducts(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$page = max(1, (int) $request->query->get('page', '1'));
		$limit = max(1, min(50, (int) $request->query->get('limit', '24')));

		/** @var list<Product> $products */
		$products = $this->publishedContentContext->runLiveOnly(fn (): array => $this->productRepository->findBy(
			['site' => $siteId],
			['id' => 'DESC'],
			$limit,
			($page - 1) * $limit,
		));

		return $this->json([
			'page' => $page,
			'limit' => $limit,
			'items' => array_map(static fn (Product $p): array => [
				'id' => $p->getId(),
				'title' => $p->getSlug() ?? '',
				'slug' => $p->getSlug(),
				'productKind' => $p->getProductKind(),
			], $products),
		]);
	}

	#[Route('/products/{slug}', name: 'api_ecommerce_v1_product_detail', methods: ['GET'])]
	public function getProduct(string $slug): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$product = $this->publishedContentContext->runLiveOnly(fn (): ?Product => $this->productRepository->findOneBy([
			'site' => $siteId,
			'slug' => trim($slug),
		]));
		if (null === $product) {
			return $this->json(['error' => 'Product not found.'], 404);
		}

		/** @var list<ProductVariant> $variants */
		$variants = $this->entityManager->getRepository(ProductVariant::class)->findBy([
			'siteId' => $siteId,
			'productId' => $product->getId(),
		]);

		$user = $this->getUser();
		$isAuthenticated = $user instanceof User && null !== $user->getId();
		$userId = $isAuthenticated ? (int) $user->getId() : null;
		$settings = $this->settingsRepository?->findForSite($siteId);
		$hidePrices = !$isAuthenticated && true === $settings?->isHidePricesFromGuests();
		$priceLabel = $settings?->getGuestPriceLabel() ?? 'Sign in for pricing';

		$pricingContext = null !== $this->pricingContextResolver ?
			$this->pricingContextResolver->resolve($siteId, $userId) :
			null;
		$customerGroupIds = null !== $pricingContext ? $pricingContext->userGroupIds : [];

		$taxonomyTermIds = [];
		$productId = (int) ($product->getId() ?? 0);
		if (!$hidePrices && $productId > 0) {
			$conn = $this->entityManager->getConnection();
			$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
			/** @var list<int|string> $termRows */
			$termRows = $conn->fetchFirstColumn(
				sprintf('SELECT term_id FROM %s.object_taxonomy_terms WHERE object_id = :objId', $qSchema),
				['objId' => $productId],
			);
			$taxonomyTermIds = array_map(static fn (int|string $id): int => (int) $id, $termRows);
		}

		$serializedVariants = [];
		foreach ($variants as $variant) {
			$variantId = $variant->getId() ?? 0;
			$basePrice = $variant->getPrice();
			if ($hidePrices) {
				$serializedVariants[] = [
					'id' => $variantId,
					'sku' => $variant->getSku(),
					'currencyCode' => $basePrice->currencyCode,
					'priceHidden' => true,
					'priceLabel' => $priceLabel,
				];
				continue;
			}

			$resolvedPrice = null;
			if (null !== $pricingContext && [] !== $this->contextualPriceResolvers) {
				$lineCtx = new LineItemPricingContext(
					siteId: $siteId,
					variantId: $variantId,
					quantity: 1,
					currencyCode: $basePrice->currencyCode,
					baseUnitPrice: $basePrice,
					customerContext: $pricingContext,
					productId: $productId > 0 ? $productId : null,
					taxonomyTermIds: $taxonomyTermIds,
					lineSubtotalMinor: $basePrice->amountMinor,
				);
				foreach ($this->contextualPriceResolvers as $ctxResolver) {
					$candidate = $ctxResolver->resolveContextualUnitPrice($lineCtx);
					if (null !== $candidate) {
						$resolvedPrice = $candidate->amountMinor;
						break;
					}
				}
			}
			if (null === $resolvedPrice) {
				foreach ($this->priceResolvers as $resolver) {
					$candidate = $resolver->resolveUnitPrice($siteId, $variantId, 1, $basePrice->currencyCode, $customerGroupIds);
					if (null !== $candidate) {
						$resolvedPrice = $candidate->amountMinor;
						break;
					}
				}
			}
			$serializedVariants[] = [
				'id' => $variantId,
				'sku' => $variant->getSku(),
				'priceMinor' => $resolvedPrice ?? $basePrice->amountMinor,
				'currencyCode' => $basePrice->currencyCode,
				'priceHidden' => false,
			];
		}

		$response = $this->json([
			'id' => $product->getId(),
			'title' => $product->getSlug() ?? '',
			'slug' => $product->getSlug(),
			'productKind' => $product->getProductKind(),
			'priceHidden' => $hidePrices,
			'variants' => $serializedVariants,
		]);

		if ($isAuthenticated || true === $settings?->isHidePricesFromGuests()) {
			$response->headers->set('Cache-Control', 'private, no-store');
		}

		return $response;
	}

	#[Route('/currencies', name: 'api_ecommerce_v1_currencies_list', methods: ['GET'])]
	public function listCurrencies(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<Currency> $currencies */
		$currencies = $this->entityManager->getRepository(Currency::class)->findBy([
			'siteId' => $siteId,
			'enabled' => true,
		]);

		return $this->json(array_map(static fn (Currency $c): array => [
			'code' => $c->getCode(),
			'isDefault' => $c->isDefault(),
		], $currencies));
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

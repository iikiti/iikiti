<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceTaxProviders\EcommerceTaxProvidersBundle;
use iikiti\Extension\EcommerceTaxProviders\Entity\TaxProviderConfig;
use iikiti\Extension\EcommerceTaxProviders\Service\VatValidationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceTaxProvidersBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/tax')]
final class StorefrontVatController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly VatValidationService $vatValidationService,
		#[Autowire(service: 'limiter.ecommerce_vat_validation')]
		private readonly RateLimiterFactory $vatLimiter,
	) {
	}

	#[Route('/validate-vat', name: 'api_ecommerce_v1_tax_validate_vat', methods: ['POST'])]
	public function validateVat(Request $request): JsonResponse
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return $this->json(['error' => 'Site context required.'], 400);
		}
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin request rejected.'], 403);
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			return $this->json(['error' => 'Site context required.'], 400);
		}

		if (!$this->vatLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		$vatId = is_array($data) && is_string($data['vatId'] ?? null) ? trim($data['vatId']) : '';
		$country = is_array($data) && is_string($data['country'] ?? null) ? strtoupper(trim($data['country'])) : null;
		if ('' === $vatId) {
			return $this->json(['error' => 'vatId is required.'], 422);
		}

		$config = $this->entityManager->getRepository(TaxProviderConfig::class)->findOneBy(['siteId' => $siteId]);
		if (!$config instanceof TaxProviderConfig || !$config->isVatValidationEnabled()) {
			return $this->json(['error' => 'VAT validation is not enabled for this site.'], 404);
		}

		$result = $this->vatValidationService->validate(
			siteId: $siteId,
			rawVatId: $vatId,
			buyerCountry: $country,
			sellerCountry: $config->getSellerCountryCode(),
			reverseChargeEnabled: $config->isVatReverseChargeEnabled(),
		);

		// Omit traderName from the public storefront response to prevent leaking sole-trader PII.
		$payload = $result->toArray();
		unset($payload['traderName']);
		$response = $this->json($payload, $result->serviceUnavailable ? 503 : 200);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	private function isSameOriginSafe(Request $request): bool
	{
		$fetchSite = strtolower($request->headers->get('Sec-Fetch-Site', ''));
		if ('cross-site' === $fetchSite) {
			return false;
		}
		$origin = trim($request->headers->get('Origin', ''));
		if ('' === $origin) {
			return true;
		}
		$originHost = UriHelper::extractNormalizedHost($origin) ?? '';
		$requestHost = strtolower($request->getHost());

		return '' !== $originHost && hash_equals($requestHost, $originHost);
	}
}

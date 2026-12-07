<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Controller\Api;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;
use iikiti\Extension\EcommerceCheckout\Service\DigitalDownloadService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceCheckoutBundle::PLUGIN_SLUG)]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/api/ecommerce/v1/account')]
final class CustomerAccountController extends AbstractController
{
	public function __construct(
		private readonly DigitalDownloadService $downloadService,
		#[Autowire(service: 'limiter.ecommerce_download_mint')]
		private readonly RateLimiterFactory $downloadMintLimiter,
	) {
	}

	#[Route('/downloads/{entitlementId}', name: 'api_ecommerce_v1_account_download', methods: ['GET'])]
	public function download(int $entitlementId, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return $this->json(['error' => 'Authentication required.'], 403);
		}

		if (!$this->downloadMintLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		if (!$this->downloadService->consumeDownloadSlot($siteId, $entitlementId, (int) $user->getId())) {
			// Uniform 404 prevents entitlement ID enumeration across users.
			return $this->json(['error' => 'Download entitlement not found or unavailable.'], 404);
		}

		$response = $this->json(['entitlementId' => $entitlementId, 'status' => 'authorized']);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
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

<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;
use iikiti\Extension\EcommerceBopis\Entity\PickupOrder;
use iikiti\Extension\EcommerceBopis\Service\PickupLifecycleService;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceBopisBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::FULFILL)]
#[Route('/api/admin/ecommerce/bopis/pickups')]
final class BopisPickupAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly PickupLifecycleService $lifecycleService,
		#[Autowire(service: 'limiter.ecommerce_bopis_handover')]
		private readonly RateLimiterFactory $handoverLimiter,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_bopis_pickups_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$criteria = ['siteId' => $siteId];
		$state = $request->query->get('state');
		if (is_string($state) && '' !== trim($state)) {
			$criteria['state'] = trim($state);
		}
		$locId = $request->query->get('businessLocationId');
		if (is_numeric($locId) && (int) $locId > 0) {
			$criteria['businessLocationId'] = (int) $locId;
		}

		/** @var list<PickupOrder> $pickups */
		$pickups = $this->entityManager->getRepository(PickupOrder::class)->findBy($criteria, ['pickupWindowStart' => 'ASC'], 100);

		return $this->json([
			'pickups' => array_map(static fn (PickupOrder $p): array => $p->toPublicArray(), $pickups),
		]);
	}

	#[Route('/{id<\d+>}/prepare', name: 'api_admin_ecommerce_bopis_pickups_prepare', methods: ['POST'])]
	public function prepare(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		try {
			$pickup = $this->lifecycleService->startPreparing($siteId, $id);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json($pickup->toPublicArray());
	}

	#[Route('/{id<\d+>}/ready', name: 'api_admin_ecommerce_bopis_pickups_ready', methods: ['POST'])]
	public function ready(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		try {
			$pickup = $this->lifecycleService->markReady($siteId, $id);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json($pickup->toPublicArray());
	}

	#[Route('/{id<\d+>}/handover', name: 'api_admin_ecommerce_bopis_pickups_handover', methods: ['POST'])]
	public function handover(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$user = $this->getUser();
		$staffUserId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : 0;

		if (
			!$this->handoverLimiter->create(sprintf('pickup:%d:%d', $siteId, $id))->consume(1)->isAccepted() ||
			!$this->handoverLimiter->create(sprintf('staff:%d:%d', $siteId, $staffUserId))->consume(1)->isAccepted()
		) {
			return $this->json(['error' => 'Too many handover attempts. Please wait and try again.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		$data = is_array($data) ? $data : [];
		$pickupCode = isset($data['pickupCode']) && is_string($data['pickupCode']) ? $data['pickupCode'] : null;
		$staffOverride = (bool) ($data['staffOverride'] ?? false);
		$overrideReason = isset($data['overrideReason']) && is_string($data['overrideReason']) ? $data['overrideReason'] : null;

		try {
			$pickup = $this->lifecycleService->handover($siteId, $id, $pickupCode, $staffUserId, $staffOverride, $overrideReason);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json($pickup->toPublicArray());
	}

	#[Route('/{id<\d+>}/cancel', name: 'api_admin_ecommerce_bopis_pickups_cancel', methods: ['POST'])]
	public function cancel(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		$reason = is_array($data) && is_string($data['reason'] ?? null) ? $data['reason'] : '';

		try {
			$pickup = $this->lifecycleService->cancel($siteId, $id, $reason);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json($pickup->toPublicArray());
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

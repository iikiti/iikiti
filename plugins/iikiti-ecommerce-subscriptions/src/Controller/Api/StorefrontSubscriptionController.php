<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Controller\Api;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionManagementService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceSubscriptionsBundle::PLUGIN_SLUG)]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/api/ecommerce/v1/account/subscriptions')]
final class StorefrontSubscriptionController extends AbstractController
{
	public function __construct(
		private readonly SubscriptionManagementService $managementService,
		#[Autowire(service: 'limiter.ecommerce_subscription_manage')]
		private readonly RateLimiterFactory $subscriptionManageLimiter,
	) {
	}

	#[Route('', name: 'api_ecommerce_v1_account_subscriptions_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->subscriptionManageLimiter->create('sub_read_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		return $this->privateJson([
			'items' => $this->managementService->listForUser($siteId, $userId),
			'availablePlans' => $this->managementService->listAvailablePlans($siteId),
		]);
	}

	#[Route('/{id}', name: 'api_ecommerce_v1_account_subscriptions_detail', methods: ['GET'])]
	public function detail(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->subscriptionManageLimiter->create('sub_read_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$detail = $this->managementService->getDetailForUser($siteId, $userId, $id);
		if (null === $detail) {
			return $this->privateJson(['error' => 'Subscription not found.'], 404);
		}

		return $this->privateJson($detail);
	}

	#[Route('/{id}/pause', name: 'api_ecommerce_v1_account_subscriptions_pause', methods: ['POST'])]
	public function pause(int $id, Request $request): JsonResponse
	{
		return $this->mutate($request, fn (int $siteId, int $userId) => $this->managementService->pause($siteId, $userId, $id));
	}

	#[Route('/{id}/resume', name: 'api_ecommerce_v1_account_subscriptions_resume', methods: ['POST'])]
	public function resume(int $id, Request $request): JsonResponse
	{
		return $this->mutate($request, fn (int $siteId, int $userId) => $this->managementService->resume($siteId, $userId, $id));
	}

	#[Route('/{id}/cancel', name: 'api_ecommerce_v1_account_subscriptions_cancel', methods: ['POST'])]
	public function cancel(int $id, Request $request): JsonResponse
	{
		$payload = json_decode($request->getContent(), true);
		$immediate = is_array($payload) && (bool) ($payload['immediate'] ?? false);

		return $this->mutate($request, fn (int $siteId, int $userId) => $this->managementService->cancel($siteId, $userId, $id, $immediate));
	}

	#[Route('/{id}/change-plan/preview', name: 'api_ecommerce_v1_account_subscriptions_plan_preview', methods: ['POST'])]
	public function previewPlanChange(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->subscriptionManageLimiter->create('sub_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$payload = json_decode($request->getContent(), true);
		$planId = is_array($payload) ? (int) ($payload['planId'] ?? 0) : 0;
		if ($planId <= 0) {
			return $this->privateJson(['error' => 'planId is required.'], 422);
		}

		try {
			return $this->privateJson($this->managementService->previewPlanChange($siteId, $userId, $id, $planId));
		} catch (\OutOfBoundsException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}
	}

	#[Route('/{id}/change-plan', name: 'api_ecommerce_v1_account_subscriptions_change_plan', methods: ['POST'])]
	public function changePlan(int $id, Request $request): JsonResponse
	{
		$payload = json_decode($request->getContent(), true);
		$planId = is_array($payload) ? (int) ($payload['planId'] ?? 0) : 0;
		if ($planId <= 0) {
			return $this->privateJson(['error' => 'planId is required.'], 422);
		}

		return $this->mutate($request, fn (int $siteId, int $userId) => $this->managementService->changePlan($siteId, $userId, $id, $planId));
	}

	/**
	 * @param callable(int, int): \iikiti\Extension\EcommerceSubscriptions\Entity\Subscription $action
	 */
	private function mutate(Request $request, callable $action): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->subscriptionManageLimiter->create('sub_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		try {
			$sub = $action($siteId, $userId);
		} catch (\OutOfBoundsException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson([
			'id' => $sub->getId(),
			'planId' => $sub->getPlanId(),
			'state' => $sub->getState(),
			'cancelAtPeriodEnd' => $sub->isCancelAtPeriodEnd(),
		]);
	}

	private function requireUserId(): ?int
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return null;
		}

		return (int) $user->getId();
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

	/**
	 * @param array<string,mixed> $data
	 */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('X-Content-Type-Options', 'nosniff');

		return $response;
	}
}

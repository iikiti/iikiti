<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceSubscriptionsBundle::PLUGIN_SLUG)]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/api/ecommerce/v1/account/subscriptions')]
final class StorefrontSubscriptionController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		#[Autowire(service: 'limiter.ecommerce_subscription_manage')]
		private readonly RateLimiterFactory $subscriptionManageLimiter,
	) {
	}

	#[Route('', name: 'api_ecommerce_v1_account_subscriptions_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return $this->json(['error' => 'Authentication required.'], 403);
		}

		if (!$this->subscriptionManageLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		/** @var list<Subscription> $subs */
		$subs = $this->entityManager->getRepository(Subscription::class)->findBy([
			'siteId' => $siteId,
			'userId' => $user->getId(),
		]);

		$response = $this->json(array_map(static fn (Subscription $s): array => [
			'id' => $s->getId(),
			'state' => $s->getState(),
			'cancelAtPeriodEnd' => $s->isCancelAtPeriodEnd(),
		], $subs));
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

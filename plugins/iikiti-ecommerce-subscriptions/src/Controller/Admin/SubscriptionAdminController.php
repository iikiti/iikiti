<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionPlan;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceSubscriptionsBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/subscriptions')]
final class SubscriptionAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	#[Route('/plans', name: 'api_admin_ecommerce_subscription_plans_list', methods: ['GET'])]
	public function listPlans(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<SubscriptionPlan> $plans */
		$plans = $this->entityManager->getRepository(SubscriptionPlan::class)->findBy(['siteId' => $siteId]);

		return $this->json(array_map(static fn (SubscriptionPlan $p): array => [
			'id' => $p->getId(),
			'variantId' => $p->getVariantId(),
			'intervalUnit' => $p->getIntervalUnit(),
			'intervalCount' => $p->getIntervalCount(),
			'billingMode' => $p->getBillingMode(),
			'priceMinor' => $p->getPriceMinor(),
			'currencyCode' => $p->getCurrencyCode(),
			'enabled' => $p->isEnabled(),
		], $plans));
	}

	#[Route('', name: 'api_admin_ecommerce_subscriptions_list', methods: ['GET'])]
	public function listSubscriptions(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<Subscription> $subs */
		$subs = $this->entityManager->getRepository(Subscription::class)->findBy(['siteId' => $siteId], ['id' => 'DESC'], 100);

		return $this->json(array_map(static fn (Subscription $s): array => [
			'id' => $s->getId(),
			'state' => $s->getState(),
			'cancelAtPeriodEnd' => $s->isCancelAtPeriodEnd(),
		], $subs));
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

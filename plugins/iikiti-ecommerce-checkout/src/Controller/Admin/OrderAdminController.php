<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Entity\ReturnRequest;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceCheckoutBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce')]
final class OrderAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	#[Route('/orders', name: 'api_admin_ecommerce_orders_list', methods: ['GET'])]
	public function listOrders(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<Order> $orders */
		$orders = $this->entityManager->getRepository(Order::class)->findBy(['siteId' => $siteId], ['id' => 'DESC'], 100);

		return $this->json(array_map(static fn (Order $o): array => [
			'id' => $o->getId(),
			'orderNumber' => $o->getOrderNumber(),
			'state' => $o->getState(),
			'totalMinor' => $o->getTotal()->amountMinor,
			'currencyCode' => $o->getTotal()->currencyCode,
			'createdAt' => $o->getCreatedAt()->format(\DateTimeInterface::ATOM),
		], $orders));
	}

	#[Route('/returns', name: 'api_admin_ecommerce_returns_list', methods: ['GET'])]
	public function listReturns(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<ReturnRequest> $returns */
		$returns = $this->entityManager->getRepository(ReturnRequest::class)->findBy(['siteId' => $siteId], ['id' => 'DESC'], 100);

		return $this->json(array_map(static fn (ReturnRequest $r): array => [
			'id' => $r->getId(),
			'orderId' => $r->getOrderId(),
			'state' => $r->getState(),
		], $returns));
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

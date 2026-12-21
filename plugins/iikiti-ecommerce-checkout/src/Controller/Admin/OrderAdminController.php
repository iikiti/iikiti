<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Entity\ReturnRequest;
use iikiti\Extension\EcommerceCore\Event\OrderModifiedEvent;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[RequiresPlugin(EcommerceCheckoutBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce')]
final class OrderAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ?AuditRecorder $auditRecorder = null,
		#[Target('ecommerce_order')]
		private readonly ?WorkflowInterface $orderWorkflow = null,
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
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

	#[Route('/orders/{id}/cancel', name: 'api_admin_ecommerce_orders_cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function cancelOrder(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var Order|null $order */
		$order = $this->entityManager->getRepository(Order::class)->findOneBy([
			'id' => $id,
			'siteId' => $siteId,
		]);
		if (!$order instanceof Order) {
			return $this->json(['error' => 'Order not found.'], 404);
		}
		if (Order::STATE_CANCELLED === $order->getState()) {
			return $this->json(['id' => $order->getId(), 'state' => $order->getState()]);
		}

		$transition = null;
		if (null !== $this->orderWorkflow) {
			if ($this->orderWorkflow->can($order, 'cancel')) {
				$transition = 'cancel';
			} elseif ($this->orderWorkflow->can($order, 'cancel_unpaid_terms')) {
				$transition = 'cancel_unpaid_terms';
			}
			if (null === $transition) {
				return $this->json(['error' => sprintf('Order in state "%s" cannot be cancelled.', $order->getState())], 409);
			}
			$this->orderWorkflow->apply($order, $transition);
		} else {
			$order->setState(Order::STATE_CANCELLED);
		}
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Admin cancelled order %s', $order->getOrderNumber()),
			action: 'ecom_order_cancelled',
			objectType: 'ecommerce_orders',
			objectId: $order->getId(),
			siteId: $siteId,
		);
		$this->eventDispatcher?->dispatch(new OrderModifiedEvent(
			siteId: $siteId,
			orderId: (int) $order->getId(),
			orderNumber: $order->getOrderNumber(),
			modificationType: 'admin_cancel',
			changes: ['transition' => $transition ?? 'cancel'],
		));

		return $this->json(['id' => $order->getId(), 'orderNumber' => $order->getOrderNumber(), 'state' => $order->getState()]);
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

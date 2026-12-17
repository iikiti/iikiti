<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Entity\ReturnRequest;

/**
 * Self-service customer Return Merchandise Authorization (RMA) service.
 */
final readonly class CustomerReturnService
{
	private const ELIGIBLE_ORDER_STATES = [
		Order::STATE_PAID,
		Order::STATE_PARTIALLY_SHIPPED,
		Order::STATE_SHIPPED,
		Order::STATE_COMPLETED,
	];

	private const OPEN_RMA_STATES = [
		ReturnRequest::STATE_REQUESTED,
		ReturnRequest::STATE_APPROVED,
		ReturnRequest::STATE_RECEIVED,
		ReturnRequest::STATE_INSPECTED,
	];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private AuditRecorder $auditRecorder,
	) {
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function listReturns(int $siteId, int $userId): array
	{
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$rows = $conn->fetchAllAssociative(
			sprintf(
				'SELECT r.id, r.order_id, o.order_number, r.state, r.reason, r.created_at
				 FROM %1$s.ecommerce_return_requests r
				 INNER JOIN %1$s.ecommerce_orders o ON o.id = r.order_id
				 WHERE r.site_id = :siteId AND o.site_id = :siteId AND o.user_id = :userId
				 ORDER BY r.created_at DESC, r.id DESC',
				$qSchema,
			),
			['siteId' => $siteId, 'userId' => $userId],
		);

		return array_map(static fn (array $r): array => [
			'id' => (int) $r['id'],
			'orderId' => (int) $r['order_id'],
			'orderNumber' => (string) $r['order_number'],
			'state' => (string) $r['state'],
			'reason' => (string) $r['reason'],
			'createdAt' => (string) $r['created_at'],
		], $rows);
	}

	public function createReturn(int $siteId, int $userId, string $orderNumber, string $reason): ReturnRequest
	{
		$trimmedOrderNumber = trim($orderNumber);
		$trimmedReason = trim($reason);
		$reasonLen = mb_strlen($trimmedReason, 'UTF-8');
		if ($reasonLen < 10 || $reasonLen > 2000) {
			throw new \InvalidArgumentException('Return reason must be between 10 and 2000 characters.');
		}

		$order = $this->entityManager->getRepository(Order::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
			'orderNumber' => $trimmedOrderNumber,
		]);
		if (!$order instanceof Order || null === $order->getId()) {
			throw new \OutOfBoundsException('Order not found.');
		}

		if (!in_array($order->getState(), self::ELIGIBLE_ORDER_STATES, true)) {
			throw new \DomainException('This order is not eligible for a return request.');
		}

		/** @var ReturnRequest $returnRequest */
		$returnRequest = $this->entityManager->wrapInTransaction(function () use ($siteId, $order, $trimmedReason): ReturnRequest {
			$existing = $this->entityManager->getRepository(ReturnRequest::class)->findBy([
				'siteId' => $siteId,
				'orderId' => $order->getId(),
			]);
			foreach ($existing as $rma) {
				if (in_array($rma->getState(), self::OPEN_RMA_STATES, true)) {
					throw new \DomainException('An open return request already exists for this order.');
				}
			}

			$rma = new ReturnRequest($siteId, $order->getId(), $trimmedReason);
			$this->entityManager->persist($rma);
			$this->entityManager->flush();

			return $rma;
		});

		$this->auditRecorder->record(
			sprintf('Customer requested return for order %s', $trimmedOrderNumber),
			'ecom_rma_requested',
			'ecommerce_return_request',
			$returnRequest->getId(),
			['order_number' => $trimmedOrderNumber],
			siteId: $siteId,
		);

		return $returnRequest;
	}
}

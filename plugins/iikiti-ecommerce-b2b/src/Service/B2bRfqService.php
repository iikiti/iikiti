<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompanyMember;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfq;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfqItem;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfqMessage;
use iikiti\Extension\EcommerceCheckout\Service\OrderCreationService;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Service\CustomerPricingContextResolver;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Manages RFQ lifecycle, negotiation thread (filtering internal seller notes from buyers),
 * and atomic single conversion to an Order using locked quoted_unit_price_minor overrides.
 */
final readonly class B2bRfqService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private B2bSequenceAllocator $sequenceAllocator,
		private OrderCreationService $orderCreationService,
		private CustomerPricingContextResolver $pricingContextResolver,
		private AuditRecorder $auditRecorder,
		#[Target('ecommerce_b2b_rfq')]
		private ?WorkflowInterface $rfqWorkflow = null,
	) {
	}

	/**
	 * @param list<array{variantId: int, quantity: int, requestedUnitPriceMinor?: int|null, notes?: string|null}> $requestedItems
	 */
	public function createRfq(
		int $siteId,
		int $companyId,
		int $userId,
		array $requestedItems,
		string $currencyCode = 'USD',
		?string $buyerNotes = null,
		?string $poNumber = null,
		bool $submitImmediately = false,
	): B2bRfq {
		if ([] === $requestedItems || count($requestedItems) > 500) {
			throw new \InvalidArgumentException('RFQ must contain between 1 and 500 line items.');
		}

		$variantIds = array_map(static fn (array $i): int => $i['variantId'], $requestedItems);
		$loaded = $this->orderCreationService->batchLoadVariantsAndTerms($siteId, $variantIds);
		$pricingCtx = $this->pricingContextResolver->resolve($siteId, $userId);

		$rfq = $this->entityManager->wrapInTransaction(function () use ($siteId, $companyId, $userId, $requestedItems, $loaded, $pricingCtx, $currencyCode, $buyerNotes, $poNumber, $submitImmediately): B2bRfq {
			$rfqNumber = $this->sequenceAllocator->nextRfqNumber($siteId);
			$rfq = new B2bRfq($siteId, $rfqNumber, $companyId, $userId, $currencyCode);
			$rfq->setBuyerNotes($buyerNotes);
			$rfq->setPoNumber($poNumber);
			if ($submitImmediately) {
				$rfq->setState(B2bRfq::STATE_SUBMITTED);
			}
			$this->entityManager->persist($rfq);
			$this->entityManager->flush();

			$subtotal = 0;
			foreach ($requestedItems as $req) {
				$vid = $req['variantId'];
				$qty = max(1, $req['quantity']);
				$vRow = $loaded['variantsById'][$vid] ?? null;
				if (null === $vRow) {
					throw new \InvalidArgumentException(sprintf('Variant %d is unavailable.', $vid));
				}
				$pid = (int) ($vRow['product_id'] ?? 0);
				$baseMinor = (int) ($vRow['price_minor'] ?? 0);
				$resolved = $this->orderCreationService->resolveUnitPrice(
					siteId: $siteId,
					variantId: $vid,
					quantity: $qty,
					currencyCode: $currencyCode,
					baseUnitPriceMinor: $baseMinor,
					pricingContext: $pricingCtx,
					productId: $pid > 0 ? $pid : null,
					taxonomyTermIds: $loaded['termsByProductId'][$pid] ?? [],
				);
				$sku = is_string($vRow['sku'] ?? null) ? $vRow['sku'] : 'SKU-'.$vid;
				$title = is_string($vRow['title'] ?? null) && '' !== trim($vRow['title']) ? $vRow['title'] : $sku;
				$item = new B2bRfqItem(
					rfqId: (int) $rfq->getId(),
					variantId: $vid,
					productId: $pid,
					sku: $sku,
					title: $title,
					quantity: $qty,
					listUnitPriceMinor: $resolved['unitPriceMinor'],
					requestedUnitPriceMinor: $req['requestedUnitPriceMinor'] ?? null,
				);
				$item->setNotes($req['notes'] ?? null);
				$this->entityManager->persist($item);
				$subtotal += $resolved['unitPriceMinor'] * $qty;
			}
			$rfq->setTotals($subtotal, 0, 0, 0);
			$this->entityManager->flush();

			return $rfq;
		});

		$this->auditRecorder->record(
			summary: sprintf('Created RFQ %s for company %d', $rfq->getRfqNumber(), $companyId),
			action: 'ecom_b2b_rfq_created',
			objectType: 'ecommerce_b2b_rfqs',
			objectId: $rfq->getId(),
			siteId: $siteId,
		);

		return $rfq;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getDetail(int $siteId, int $rfqId, ?int $companyScopeId = null, bool $isSellerView = false): ?array
	{
		/** @var B2bRfq|null $rfq */
		$rfq = $this->entityManager->getRepository(B2bRfq::class)->findOneBy([
			'id' => $rfqId,
			'siteId' => $siteId,
		]);
		if (!$rfq instanceof B2bRfq) {
			return null;
		}
		if (null !== $companyScopeId && $rfq->getCompanyId() !== $companyScopeId) {
			return null;
		}

		/** @var list<B2bRfqItem> $items */
		$items = $this->entityManager->getRepository(B2bRfqItem::class)->findBy(['rfqId' => $rfqId], ['id' => 'ASC']);
		$msgCriteria = ['rfqId' => $rfqId];
		if (!$isSellerView) {
			// Strictly exclude seller internal notes from buyer responses.
			$msgCriteria['isInternal'] = false;
		}
		/** @var list<B2bRfqMessage> $messages */
		$messages = $this->entityManager->getRepository(B2bRfqMessage::class)->findBy($msgCriteria, ['createdAt' => 'ASC', 'id' => 'ASC']);

		$data = $rfq->toArray($isSellerView);
		$data['items'] = array_map(static fn (B2bRfqItem $i): array => $i->toArray(), $items);
		$data['messages'] = array_map(static fn (B2bRfqMessage $m): array => $m->toArray(), $messages);

		return $data;
	}

	/**
	 * @param array<int, int> $quotedPricesByItemId Map of rfq_item.id => quoted_unit_price_minor
	 */
	public function sendQuote(
		int $siteId,
		int $rfqId,
		int $sellerUserId,
		array $quotedPricesByItemId,
		int $discountMinor,
		int $shippingMinor,
		int $taxMinor,
		\DateTimeImmutable $validUntil,
		?string $sellerNotes = null,
	): B2bRfq {
		$rfq = $this->entityManager->wrapInTransaction(function () use ($siteId, $rfqId, $sellerUserId, $quotedPricesByItemId, $discountMinor, $shippingMinor, $taxMinor, $validUntil, $sellerNotes): B2bRfq {
			/** @var B2bRfq|null $entity */
			$entity = $this->entityManager->find(B2bRfq::class, $rfqId, LockMode::PESSIMISTIC_WRITE);
			if (!$entity instanceof B2bRfq || $entity->getSiteId() !== $siteId) {
				throw new \OutOfBoundsException('RFQ not found.');
			}
			if (null !== $this->rfqWorkflow && !$this->rfqWorkflow->can($entity, 'send_quote')) {
				throw new \DomainException(sprintf('RFQ in state "%s" cannot be quoted.', $entity->getState()));
			}

			/** @var list<B2bRfqItem> $items */
			$items = $this->entityManager->getRepository(B2bRfqItem::class)->findBy(['rfqId' => $rfqId]);
			$subtotal = 0;
			foreach ($items as $item) {
				$iid = (int) $item->getId();
				if (isset($quotedPricesByItemId[$iid])) {
					$item->setQuotedUnitPriceMinor($quotedPricesByItemId[$iid]);
				}
				$subtotal += $item->getEffectiveUnitPriceMinor() * $item->getQuantity();
			}

			$entity->setAssignedSalesUserId($sellerUserId);
			$entity->setSellerNotes($sellerNotes);
			$entity->setValidUntil($validUntil);
			$entity->setTotals($subtotal, $discountMinor, $taxMinor, $shippingMinor);
			if (null !== $this->rfqWorkflow) {
				$this->rfqWorkflow->apply($entity, 'send_quote');
			} else {
				$entity->setState(B2bRfq::STATE_QUOTED);
			}
			$this->entityManager->flush();

			return $entity;
		});

		$this->auditRecorder->record(
			summary: sprintf('Quoted RFQ %s total %d %s', $rfq->getRfqNumber(), $rfq->getTotalMinor(), $rfq->getCurrencyCode()),
			action: 'ecom_b2b_rfq_quoted',
			objectType: 'ecommerce_b2b_rfqs',
			objectId: $rfq->getId(),
			siteId: $siteId,
		);

		return $rfq;
	}

	public function transitionBuyer(int $siteId, int $rfqId, int $companyId, string $transition): B2bRfq
	{
		$allowed = [
			'submit' => B2bRfq::STATE_SUBMITTED,
			'request_revision' => B2bRfq::STATE_REVISION_REQUESTED,
			'accept' => B2bRfq::STATE_ACCEPTED,
			'cancel' => B2bRfq::STATE_CANCELLED,
		];
		if (!isset($allowed[$transition])) {
			throw new \InvalidArgumentException(sprintf('Transition "%s" is not allowed for buyers.', $transition));
		}

		$expired = false;
		$rfq = $this->entityManager->wrapInTransaction(function () use ($siteId, $rfqId, $companyId, $transition, $allowed, &$expired): B2bRfq {
			/** @var B2bRfq|null $entity */
			$entity = $this->entityManager->find(B2bRfq::class, $rfqId, LockMode::PESSIMISTIC_WRITE);
			if (!$entity instanceof B2bRfq || $entity->getSiteId() !== $siteId || $entity->getCompanyId() !== $companyId) {
				throw new \OutOfBoundsException('RFQ not found.');
			}
			if ('accept' === $transition && $entity->isExpiredAt(new \DateTimeImmutable())) {
				$entity->setState(B2bRfq::STATE_EXPIRED);
				$this->entityManager->flush();
				$expired = true;

				return $entity;
			}
			if (null !== $this->rfqWorkflow) {
				if (!$this->rfqWorkflow->can($entity, $transition)) {
					throw new \DomainException(sprintf('Transition "%s" is not allowed from state "%s".', $transition, $entity->getState()));
				}
				$this->rfqWorkflow->apply($entity, $transition);
			} else {
				$entity->setState($allowed[$transition]);
			}
			$this->entityManager->flush();

			return $entity;
		});

		if ($expired) {
			throw new \DomainException('This quote has expired.');
		}

		return $rfq;
	}

	public function addMessage(int $siteId, int $rfqId, int $authorUserId, string $side, string $body, bool $isInternal = false, ?int $companyScopeId = null): B2bRfqMessage
	{
		/** @var B2bRfq|null $rfq */
		$rfq = $this->entityManager->getRepository(B2bRfq::class)->findOneBy(['id' => $rfqId, 'siteId' => $siteId]);
		if (!$rfq instanceof B2bRfq || (null !== $companyScopeId && $rfq->getCompanyId() !== $companyScopeId)) {
			throw new \OutOfBoundsException('RFQ not found.');
		}
		$msg = new B2bRfqMessage($rfqId, $authorUserId, $side, $body, $isInternal);
		$this->entityManager->persist($msg);
		$this->entityManager->flush();

		return $msg;
	}

	/**
	 * Atomic single conversion of an accepted RFQ to an Order using locked quoted unit prices.
	 * Rejects plain `buyer` role with \DomainException('approval_required') if total exceeds threshold.
	 *
	 * @return array{rfq: B2bRfq, orderNumber: string, state: string, invoiceNumber: string|null}
	 */
	public function convertToOrder(
		int $siteId,
		int $rfqId,
		int $companyId,
		int $userId,
		string $customerEmail,
		string $paymentMethod = 'net_terms',
		?string $poNumber = null,
	): array {
		if (!in_array($paymentMethod, ['net_terms', 'standard'], true)) {
			throw new \DomainException('Invalid payment method for quote conversion.');
		}

		$creationResult = null;
		$expired = false;
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $rfqId, $companyId, $userId, $customerEmail, $paymentMethod, $poNumber, &$creationResult, &$expired): array {
			// Step 1 of Global Lock Ordering Invariant: lock B2bRfq.
			/** @var B2bRfq|null $rfq */
			$rfq = $this->entityManager->find(B2bRfq::class, $rfqId, LockMode::PESSIMISTIC_WRITE);
			if (!$rfq instanceof B2bRfq || $rfq->getSiteId() !== $siteId || $rfq->getCompanyId() !== $companyId) {
				throw new \OutOfBoundsException('RFQ not found.');
			}
			if (B2bRfq::STATE_CONVERTED === $rfq->getState()) {
				throw new \DomainException('RFQ has already been converted to an order.');
			}
			if (B2bRfq::STATE_ACCEPTED !== $rfq->getState()) {
				throw new \DomainException('RFQ must be accepted before conversion.');
			}
			if ($rfq->isExpiredAt(new \DateTimeImmutable())) {
				$rfq->setState(B2bRfq::STATE_EXPIRED);
				$this->entityManager->flush();
				$expired = true;

				return ['rfq' => $rfq, 'orderNumber' => '', 'state' => B2bRfq::STATE_EXPIRED, 'invoiceNumber' => null];
			}

			/** @var B2bCompany|null $company */
			$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy(['id' => $companyId, 'siteId' => $siteId]);
			/** @var B2bCompanyMember|null $member */
			$member = $this->entityManager->getRepository(B2bCompanyMember::class)->findOneBy(['siteId' => $siteId, 'companyId' => $companyId, 'userId' => $userId, 'status' => B2bCompanyMember::STATUS_ACTIVE]);
			if (!$company instanceof B2bCompany || !$company->isActive() || !$member instanceof B2bCompanyMember) {
				throw new \DomainException('Active company membership required.');
			}
			if (null !== $member->getId()) {
				$this->entityManager->lock($member, LockMode::PESSIMISTIC_WRITE);
			}

			$effectivePo = null !== $poNumber && '' !== trim($poNumber) ? trim($poNumber) : $rfq->getPoNumber();
			if ('net_terms' === $paymentMethod) {
				if (!$member->isCanPlacePo()) {
					throw new \DomainException('Your buyer role is not permitted to place Purchase Orders.');
				}
				if (strtoupper($company->getCurrencyCode()) !== strtoupper($rfq->getCurrencyCode())) {
					throw new \DomainException('currency_mismatch');
				}
				if ($company->isPoRequired() && (null === $effectivePo || '' === $effectivePo)) {
					throw new \DomainException('A Purchase Order (PO) number is required.');
				}
			}

			$threshold = $member->getApprovalThresholdMinor();
			$perOrder = $member->getSpendingLimitPerOrderMinor();
			$monthlyLimit = $member->getMonthlySpendingLimitMinor();
			$exceedsMonthly = false;
			if (null !== $monthlyLimit) {
				$conn = $this->entityManager->getConnection();
				$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
				$monthStart = new \DateTimeImmutable('first day of this month 00:00:00 UTC')->format(\DateTimeInterface::ATOM);
				$monthSpend = (int) $conn->fetchOne(
					sprintf("SELECT COALESCE(SUM(o.total_minor), 0) FROM %1\$s.ecommerce_b2b_order_meta m INNER JOIN %1\$s.ecommerce_orders o ON o.id = m.order_id WHERE m.site_id = :siteId AND m.company_id = :companyId AND m.ordered_by_user_id = :userId AND m.created_at >= :monthStart AND o.state <> 'cancelled'", $q),
					['siteId' => $siteId, 'companyId' => $companyId, 'userId' => $userId, 'monthStart' => $monthStart],
				);
				$exceedsMonthly = ($monthSpend + $rfq->getTotalMinor()) > $monthlyLimit;
			}
			if (
				!$member->canApprovePurchases() &&
				((null !== $threshold && $rfq->getTotalMinor() > $threshold) || (null !== $perOrder && $rfq->getTotalMinor() > $perOrder) || $exceedsMonthly)
			) {
				throw new \DomainException('approval_required');
			}

			/** @var list<B2bRfqItem> $items */
			$items = $this->entityManager->getRepository(B2bRfqItem::class)->findBy(['rfqId' => $rfqId], ['variantId' => 'ASC']);
			$variantIds = array_map(static fn (B2bRfqItem $i): int => $i->getVariantId(), $items);
			$loaded = $this->orderCreationService->batchLoadVariantsAndTerms($siteId, $variantIds);

			$lines = [];
			foreach ($items as $item) {
				$vRow = $loaded['variantsById'][$item->getVariantId()] ?? null;
				if (null === $vRow) {
					throw new \DomainException(sprintf('SKU %s is no longer available.', $item->getSku()));
				}
				$unitMinor = $item->getEffectiveUnitPriceMinor();
				$qty = $item->getQuantity();
				$pid = (int) ($vRow['product_id'] ?? $item->getProductId());
				$lines[] = [
					'variantId' => $item->getVariantId(),
					'productId' => $pid,
					'sku' => $item->getSku(),
					'title' => $item->getTitle(),
					'quantity' => $qty,
					'unitPriceMinor' => $unitMinor,
					'totalMinor' => $unitMinor * $qty,
					'taxClassCode' => is_string($vRow['tax_class_code'] ?? null) && '' !== trim($vRow['tax_class_code']) ? trim($vRow['tax_class_code']) : 'standard',
					'taxonomyTermIds' => $loaded['termsByProductId'][$pid] ?? [],
				];
			}

			$pricingCtx = $this->pricingContextResolver->resolve($siteId, $userId);
			$creationResult = $this->orderCreationService->createOrderInTransaction(
				siteId: $siteId,
				cartId: null,
				userId: $userId,
				isAuthenticated: true,
				customerEmail: $customerEmail,
				customerPhone: null,
				pricingContext: $pricingCtx,
				lines: $lines,
				currency: $rfq->getCurrencyCode(),
				fulfillmentFee: Money::ofMinor($rfq->getShippingMinor(), $rfq->getCurrencyCode()),
				fulfillmentFeeLabel: 'Quoted Shipping',
				fulfillmentMode: 'shipping',
				fulfillmentSelection: ['shippingAddress' => $rfq->getShippingAddressJson() ?? []],
				fulfillmentProcessor: null,
				destination: ['country' => ''],
				effectiveVatId: null,
				appliedCouponCode: null,
				priceListOrAccountDiscountApplied: false,
				requestedTenders: [],
				salesChannel: 'b2b_rfq',
				paymentMethod: $paymentMethod,
				metadata: [
					'poNumber' => $effectivePo,
					'rfqId' => $rfq->getId(),
				],
				skipDiscountEvaluators: true,
				explicitDiscountOverride: Money::ofMinor($rfq->getDiscountMinor(), $rfq->getCurrencyCode()),
				explicitDiscountLabel: 'Quote Discount ('.$rfq->getRfqNumber().')',
				explicitTaxOverride: Money::ofMinor($rfq->getTaxMinor(), $rfq->getCurrencyCode()),
			);

			$order = $creationResult['order'];
			$rfq->setConvertedOrderId($order->getId());
			$rfq->setPoNumber($effectivePo);
			if (null !== $this->rfqWorkflow && $this->rfqWorkflow->can($rfq, 'convert')) {
				$this->rfqWorkflow->apply($rfq, 'convert');
			} else {
				$rfq->setState(B2bRfq::STATE_CONVERTED);
			}
			$this->entityManager->flush();

			return [
				'rfq' => $rfq,
				'orderNumber' => $order->getOrderNumber(),
				'state' => $order->getState(),
				'invoiceNumber' => is_string($creationResult['mergedMeta']['invoiceNumber'] ?? null) ? $creationResult['mergedMeta']['invoiceNumber'] : null,
			];
		});

		if ($expired) {
			throw new \DomainException('This quote has expired.');
		}

		if (null !== $creationResult) {
			$this->orderCreationService->dispatchPostCommit($creationResult);
		}
		$this->auditRecorder->record(
			summary: sprintf('Converted RFQ %s -> order %s', $result['rfq']->getRfqNumber(), $result['orderNumber']),
			action: 'ecom_b2b_rfq_converted',
			objectType: 'ecommerce_b2b_rfqs',
			objectId: $rfqId,
			siteId: $siteId,
		);

		return $result;
	}
}

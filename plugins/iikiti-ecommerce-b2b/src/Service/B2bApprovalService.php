<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompanyMember;
use iikiti\Extension\EcommerceB2b\Entity\B2bPurchaseApproval;
use iikiti\Extension\EcommerceCheckout\Entity\Cart;
use iikiti\Extension\EcommerceCheckout\Entity\CartItem;
use iikiti\Extension\EcommerceCheckout\Service\OrderCreationService;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Service\CustomerPricingContextResolver;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Manages B2B purchase approval decisions (no self-approval, uniform cross-company 404,
 * frozen-snapshot pricing until expires_at, atomic conversion via OrderCreationService).
 */
final readonly class B2bApprovalService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private OrderCreationService $orderCreationService,
		private CustomerPricingContextResolver $pricingContextResolver,
		private AuditRecorder $auditRecorder,
		#[Target('ecommerce_b2b_approval')]
		private ?WorkflowInterface $approvalWorkflow = null,
	) {
	}

	/**
	 * @return array{approval: B2bPurchaseApproval, orderNumber: string, state: string, invoiceNumber: string|null}
	 */
	public function approve(
		int $siteId,
		int $approvalId,
		int $deciderUserId,
		?int $companyScopeId = null,
		bool $isMerchantAdmin = false,
		?string $note = null,
	): array {
		$creationResult = null;
		$expired = false;
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $approvalId, $deciderUserId, $companyScopeId, $isMerchantAdmin, $note, &$creationResult, &$expired): array {
			// Step 1 of Global Lock Ordering Invariant: lock B2bPurchaseApproval.
			/** @var B2bPurchaseApproval|null $approval */
			$approval = $this->entityManager->find(B2bPurchaseApproval::class, $approvalId, LockMode::PESSIMISTIC_WRITE);
			if (!$approval instanceof B2bPurchaseApproval || $approval->getSiteId() !== $siteId) {
				throw new \OutOfBoundsException('Approval request not found.');
			}
			if (null !== $companyScopeId && $approval->getCompanyId() !== $companyScopeId) {
				// Uniform 404 across companies prevents ID enumeration.
				throw new \OutOfBoundsException('Approval request not found.');
			}
			if (B2bPurchaseApproval::STATE_PENDING !== $approval->getState()) {
				throw new \DomainException(sprintf('Approval request is in state "%s" and cannot be approved.', $approval->getState()));
			}
			if ($approval->isExpiredAt(new \DateTimeImmutable())) {
				$approval->setState(B2bPurchaseApproval::STATE_EXPIRED);
				$this->entityManager->flush();
				$expired = true;

				return ['approval' => $approval, 'orderNumber' => '', 'state' => B2bPurchaseApproval::STATE_EXPIRED, 'invoiceNumber' => null];
			}
			if (!$this->isCompanyActive($siteId, $approval->getCompanyId())) {
				throw new \DomainException('Company account is suspended or inactive.');
			}
			if (!$isMerchantAdmin && $approval->getRequestedByUserId() === $deciderUserId) {
				throw new \DomainException('Buyers cannot approve their own purchase requests.');
			}

			$snapshot = $approval->getCartSnapshotJson();
			/** @var list<array<string, mixed>> $snapLines */
			$snapLines = is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];
			if ([] === $snapLines) {
				throw new \DomainException('Approval snapshot has no line items.');
			}

			$variantIds = array_map(static fn (array $l): int => (int) ($l['variantId'] ?? 0), $snapLines);
			$loaded = $this->orderCreationService->batchLoadVariantsAndTerms($siteId, $variantIds);
			$lines = [];
			foreach ($snapLines as $sl) {
				$vid = (int) ($sl['variantId'] ?? 0);
				$vRow = $loaded['variantsById'][$vid] ?? null;
				if (null === $vRow) {
					throw new \DomainException('One or more items in this approval request are no longer available.');
				}
				$pid = (int) ($vRow['product_id'] ?? 0);
				$qty = max(1, (int) ($sl['quantity'] ?? 1));
				// Honor frozen snapshot unit price (never silently re-price above what approver authorized).
				$unitMinor = max(0, (int) ($sl['unitPriceMinor'] ?? 0));
				$lines[] = [
					'variantId' => $vid,
					'productId' => $pid,
					'sku' => is_string($vRow['sku'] ?? null) ? $vRow['sku'] : (string) ($sl['sku'] ?? 'SKU-'.$vid),
					'title' => is_string($vRow['title'] ?? null) && '' !== trim($vRow['title']) ? $vRow['title'] : (string) ($sl['title'] ?? 'Item'),
					'quantity' => $qty,
					'unitPriceMinor' => $unitMinor,
					'totalMinor' => $unitMinor * $qty,
					'taxClassCode' => is_string($vRow['tax_class_code'] ?? null) && '' !== trim($vRow['tax_class_code']) ? trim($vRow['tax_class_code']) : 'standard',
					'taxonomyTermIds' => $loaded['termsByProductId'][$pid] ?? [],
				];
			}

			$pricingCtx = $this->pricingContextResolver->resolve($siteId, $approval->getRequestedByUserId());
			$shippingMinor = max(0, (int) ($snapshot['shippingFeeMinor'] ?? 0));
			$fulfillmentMode = is_string($snapshot['fulfillmentMode'] ?? null) ? $snapshot['fulfillmentMode'] : 'shipping';
			/** @var array<string, mixed> $fulfillmentSelection */
			$fulfillmentSelection = is_array($snapshot['fulfillmentSelection'] ?? null) ? $snapshot['fulfillmentSelection'] : [];
			/** @var array<string, mixed> $destination */
			$destination = is_array($snapshot['destination'] ?? null) ? $snapshot['destination'] : ['country' => ''];

			$creationResult = $this->orderCreationService->createOrderInTransaction(
				siteId: $siteId,
				cartId: $approval->getCartId(),
				userId: $approval->getRequestedByUserId(),
				isAuthenticated: true,
				customerEmail: is_string($snapshot['customerEmail'] ?? null) ? $snapshot['customerEmail'] : '',
				customerPhone: is_string($snapshot['customerPhone'] ?? null) ? $snapshot['customerPhone'] : null,
				pricingContext: $pricingCtx,
				lines: $lines,
				currency: $approval->getCurrencyCode(),
				fulfillmentFee: Money::ofMinor($shippingMinor, $approval->getCurrencyCode()),
				fulfillmentFeeLabel: is_string($snapshot['shippingFeeLabel'] ?? null) ? $snapshot['shippingFeeLabel'] : 'Shipping',
				fulfillmentMode: $fulfillmentMode,
				fulfillmentSelection: $fulfillmentSelection,
				fulfillmentProcessor: null,
				destination: $destination,
				effectiveVatId: is_string($snapshot['vatId'] ?? null) ? $snapshot['vatId'] : null,
				appliedCouponCode: is_string($snapshot['appliedCouponCode'] ?? null) ? $snapshot['appliedCouponCode'] : null,
				priceListOrAccountDiscountApplied: (bool) ($snapshot['priceListOrAccountDiscountApplied'] ?? false),
				requestedTenders: [],
				salesChannel: 'b2b',
				paymentMethod: $approval->getPaymentMethodCode(),
				metadata: [
					'poNumber' => $approval->getPoNumber(),
					'approvalRequestId' => $approval->getId(),
					'approvedByUserId' => $deciderUserId,
				],
			);

			$order = $creationResult['order'];
			$approval->recordDecision($deciderUserId, $note);
			$approval->setOrderId($order->getId());
			if (null !== $this->approvalWorkflow && $this->approvalWorkflow->can($approval, 'approve')) {
				$this->approvalWorkflow->apply($approval, 'approve');
			} else {
				$approval->setState(B2bPurchaseApproval::STATE_APPROVED);
			}
			if (null !== $this->approvalWorkflow && $this->approvalWorkflow->can($approval, 'convert')) {
				$this->approvalWorkflow->apply($approval, 'convert');
			} else {
				$approval->setState(B2bPurchaseApproval::STATE_CONVERTED);
			}

			// Clear requester's cart if still referencing the approved request.
			if (null !== $approval->getCartId()) {
				$cart = $this->entityManager->find(Cart::class, $approval->getCartId());
				if ($cart instanceof Cart) {
					$cartItems = $this->entityManager->getRepository(CartItem::class)->findBy(['cartId' => $cart->getId()]);
					foreach ($cartItems as $ci) {
						$this->entityManager->remove($ci);
					}
					$cart->setAppliedCouponCode(null);
				}
			}

			$this->entityManager->flush();

			return [
				'approval' => $approval,
				'orderNumber' => $order->getOrderNumber(),
				'state' => $order->getState(),
				'invoiceNumber' => is_string($creationResult['mergedMeta']['invoiceNumber'] ?? null) ? $creationResult['mergedMeta']['invoiceNumber'] : null,
			];
		});

		if ($expired) {
			throw new \DomainException('Approval request has expired and must be resubmitted.');
		}
		if (null !== $creationResult) {
			$this->orderCreationService->dispatchPostCommit($creationResult);
		}
		$this->auditRecorder->record(
			summary: sprintf('Approved purchase request #%d -> order %s', $approvalId, $result['orderNumber']),
			action: 'ecom_b2b_approval_decided',
			objectType: 'ecommerce_b2b_approval_requests',
			objectId: $approvalId,
			siteId: $siteId,
		);

		return $result;
	}

	public function reject(int $siteId, int $approvalId, int $deciderUserId, ?int $companyScopeId = null, ?string $note = null): B2bPurchaseApproval
	{
		$approval = $this->entityManager->wrapInTransaction(function () use ($siteId, $approvalId, $deciderUserId, $companyScopeId, $note): B2bPurchaseApproval {
			/** @var B2bPurchaseApproval|null $req */
			$req = $this->entityManager->find(B2bPurchaseApproval::class, $approvalId, LockMode::PESSIMISTIC_WRITE);
			if (!$req instanceof B2bPurchaseApproval || $req->getSiteId() !== $siteId) {
				throw new \OutOfBoundsException('Approval request not found.');
			}
			if (null !== $companyScopeId && $req->getCompanyId() !== $companyScopeId) {
				throw new \OutOfBoundsException('Approval request not found.');
			}
			if (B2bPurchaseApproval::STATE_PENDING !== $req->getState()) {
				throw new \DomainException(sprintf('Approval request is in state "%s".', $req->getState()));
			}
			$req->recordDecision($deciderUserId, $note);
			if (null !== $this->approvalWorkflow && $this->approvalWorkflow->can($req, 'reject')) {
				$this->approvalWorkflow->apply($req, 'reject');
			} else {
				$req->setState(B2bPurchaseApproval::STATE_REJECTED);
			}
			$this->entityManager->flush();

			return $req;
		});

		$this->auditRecorder->record(
			summary: sprintf('Rejected purchase request #%d', $approvalId),
			action: 'ecom_b2b_approval_decided',
			objectType: 'ecommerce_b2b_approval_requests',
			objectId: $approvalId,
			siteId: $siteId,
		);

		return $approval;
	}

	public function assertApproverMember(int $siteId, int $userId): B2bCompanyMember
	{
		/** @var B2bCompanyMember|null $member */
		$member = $this->entityManager->getRepository(B2bCompanyMember::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
			'status' => B2bCompanyMember::STATUS_ACTIVE,
		]);
		if (!$member instanceof B2bCompanyMember || !$member->canApprovePurchases()) {
			throw new \DomainException('Company approver or admin role is required.');
		}

		return $member;
	}

	public function isCompanyActive(int $siteId, int $companyId): bool
	{
		$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy(['id' => $companyId, 'siteId' => $siteId]);

		return $company instanceof B2bCompany && $company->isActive();
	}
}

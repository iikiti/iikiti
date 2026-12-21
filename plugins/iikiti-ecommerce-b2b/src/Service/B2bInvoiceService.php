<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bInvoice;
use iikiti\Extension\EcommerceB2b\Entity\B2bInvoicePayment;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCore\Event\PaymentStateChangedEvent;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Authoritative AR invoice and credit ledger service for Net-30/60 B2B orders.
 */
final readonly class B2bInvoiceService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private B2bSequenceAllocator $sequenceAllocator,
		private AuditRecorder $auditRecorder,
		#[Target('ecommerce_b2b_invoice')]
		private ?WorkflowInterface $invoiceWorkflow = null,
		#[Target('ecommerce_order')]
		private ?WorkflowInterface $orderWorkflow = null,
		private ?EventDispatcherInterface $eventDispatcher = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * Atomically debits B2bCompany.credit_used_minor via guarded SQL UPDATE and issues a B2B invoice.
	 * MUST be called inside the caller's active DB transaction respecting the Global Lock Ordering Invariant.
	 */
	public function issueForOrderInTransaction(
		int $siteId,
		int $orderId,
		int $companyId,
		?string $poNumber,
		string $currencyCode,
		int $paymentTermsDays,
		int $subtotalMinor,
		int $discountMinor,
		int $taxMinor,
		int $shippingMinor,
		int $totalMinor,
	): B2bInvoice {
		$conn = $this->entityManager->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$currency = strtoupper(trim($currencyCode));

		// Verify company currency matches invoice currency (prevent cross-currency credit debit).
		$companyCurrency = $conn->fetchOne(
			sprintf('SELECT currency_code FROM %s.ecommerce_b2b_companies WHERE id = :id AND site_id = :siteId', $q),
			['id' => $companyId, 'siteId' => $siteId],
		);
		if (false === $companyCurrency || strtoupper((string) $companyCurrency) !== $currency) {
			throw new \DomainException('currency_mismatch');
		}

		// Step 4: Guarded atomic credit debit (NO DB CHECK credit_used <= credit_limit so admins can lower limits safely).
		$affected = $conn->executeStatement(
			sprintf(
				"UPDATE %s.ecommerce_b2b_companies SET credit_used_minor = credit_used_minor + :amt, updated_at = NOW()::timestamptz(0) WHERE id = :id AND site_id = :siteId AND status = 'active' AND net_terms_enabled = TRUE AND credit_used_minor + :amt <= credit_limit_minor",
				$q,
			),
			['amt' => max(0, $totalMinor), 'id' => $companyId, 'siteId' => $siteId],
		);
		if (1 !== $affected) {
			throw new \DomainException('credit_limit_exceeded');
		}

		$invoiceNumber = $this->sequenceAllocator->nextInvoiceNumber($siteId);
		$invoice = new B2bInvoice(
			siteId: $siteId,
			invoiceNumber: $invoiceNumber,
			orderId: $orderId,
			companyId: $companyId,
			poNumber: $poNumber,
			currencyCode: $currency,
			paymentTermsDays: $paymentTermsDays,
			subtotalMinor: $subtotalMinor,
			discountMinor: $discountMinor,
			taxMinor: $taxMinor,
			shippingMinor: $shippingMinor,
			totalMinor: $totalMinor,
			issuedAt: new \DateTimeImmutable(),
		);
		// Auto-settle $0 Net-Terms invoices immediately so they never stick in issued/overdue.
		if (0 === max(0, $totalMinor)) {
			$invoice->setState(B2bInvoice::STATE_PAID);
			$order = $this->entityManager->find(Order::class, $orderId);
			if ($order instanceof Order) {
				$order->setPaidAt(new \DateTimeImmutable());
				if (Order::STATE_AWAITING_PAYMENT === $order->getState()) {
					if (null !== $this->orderWorkflow && $this->orderWorkflow->can($order, 'confirm_payment')) {
						$this->orderWorkflow->apply($order, 'confirm_payment');
					} else {
						$order->setState(Order::STATE_PAID);
					}
				}
			}
		} else {
			$invoice->setState(B2bInvoice::STATE_ISSUED);
		}
		$this->entityManager->persist($invoice);
		$this->entityManager->flush();

		return $invoice;
	}

	/**
	 * Records an idempotent partial or full payment against an invoice, rejecting overpayments.
	 *
	 * @return array{invoice: B2bInvoice, payment: B2bInvoicePayment, duplicate: bool, settled: bool}
	 */
	public function recordPayment(
		int $siteId,
		int $invoiceId,
		int $amountMinor,
		string $method,
		string $idempotencyKey,
		?string $reference = null,
		?int $recordedByUserId = null,
		?string $notes = null,
	): array {
		if ($amountMinor <= 0) {
			throw new \InvalidArgumentException('Payment amount must be positive.');
		}
		$idemKey = trim($idempotencyKey);
		if ('' === $idemKey) {
			throw new \InvalidArgumentException('idempotencyKey is required.');
		}

		try {
			$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $invoiceId, $amountMinor, $method, $idemKey, $reference, $recordedByUserId, $notes): array {
				// Lock B2bInvoice FIRST before checking idempotencyKey to prevent races.
				/** @var B2bInvoice|null $invoice */
				$invoice = $this->entityManager->find(B2bInvoice::class, $invoiceId, LockMode::PESSIMISTIC_WRITE);
				if (!$invoice instanceof B2bInvoice || $invoice->getSiteId() !== $siteId) {
					throw new \OutOfBoundsException('Invoice not found.');
				}

				/** @var B2bInvoicePayment|null $existingPayment */
				$existingPayment = $this->entityManager->getRepository(B2bInvoicePayment::class)->findOneBy([
					'siteId' => $siteId,
					'idempotencyKey' => $idemKey,
				]);
				if ($existingPayment instanceof B2bInvoicePayment) {
					if ($existingPayment->getInvoiceId() !== $invoiceId) {
						throw new \DomainException('Idempotency key belongs to a different invoice.');
					}

					return ['invoice' => $invoice, 'payment' => $existingPayment, 'duplicate' => true, 'settled' => B2bInvoice::STATE_PAID === $invoice->getState()];
				}
				if (in_array($invoice->getState(), [B2bInvoice::STATE_VOID, B2bInvoice::STATE_PAID], true)) {
					throw new \DomainException(sprintf('Cannot record payment on invoice in state "%s".', $invoice->getState()));
				}
				if ($amountMinor > $invoice->getBalanceMinor()) {
					throw new \DomainException('Payment amount exceeds remaining invoice balance.');
				}

				$invoice->applyPayment($amountMinor);
				$settled = 0 === $invoice->getBalanceMinor();
				$transition = $settled ? 'mark_paid' : 'record_partial';
				if (null !== $this->invoiceWorkflow && $this->invoiceWorkflow->can($invoice, $transition)) {
					$this->invoiceWorkflow->apply($invoice, $transition);
				} else {
					$invoice->setState($settled ? B2bInvoice::STATE_PAID : B2bInvoice::STATE_PARTIALLY_PAID);
				}

				$payment = new B2bInvoicePayment(
					siteId: $siteId,
					invoiceId: (int) $invoice->getId(),
					companyId: $invoice->getCompanyId(),
					amountMinor: $amountMinor,
					currencyCode: $invoice->getCurrencyCode(),
					method: $method,
					idempotencyKey: $idemKey,
					reference: $reference,
					recordedByUserId: $recordedByUserId,
					notes: $notes,
				);
				$this->entityManager->persist($payment);

				// Release credit used, clamped at 0.
				$conn = $this->entityManager->getConnection();
				$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
				$conn->executeStatement(
					sprintf('UPDATE %s.ecommerce_b2b_companies SET credit_used_minor = GREATEST(0, credit_used_minor - :amt), updated_at = NOW()::timestamptz(0) WHERE id = :companyId AND site_id = :siteId', $q),
					['amt' => $amountMinor, 'companyId' => $invoice->getCompanyId(), 'siteId' => $siteId],
				);

				// Decoupled payment settlement: always set Order::$paidAt; fire confirm_payment ONLY when awaiting_payment.
				if ($settled) {
					/** @var Order|null $order */
					$order = $this->entityManager->find(Order::class, $invoice->getOrderId(), LockMode::PESSIMISTIC_WRITE);
					if ($order instanceof Order) {
						$order->setPaidAt(new \DateTimeImmutable());
						if (Order::STATE_AWAITING_PAYMENT === $order->getState()) {
							if (null !== $this->orderWorkflow && $this->orderWorkflow->can($order, 'confirm_payment')) {
								$this->orderWorkflow->apply($order, 'confirm_payment');
							} else {
								$order->setState(Order::STATE_PAID);
							}
						}
					}
				}

				$this->entityManager->flush();

				return ['invoice' => $invoice, 'payment' => $payment, 'duplicate' => false, 'settled' => $settled];
			});
		} catch (UniqueConstraintViolationException) {
			/** @var B2bInvoicePayment|null $existingPayment */
			$existingPayment = $this->entityManager->getRepository(B2bInvoicePayment::class)->findOneBy([
				'siteId' => $siteId,
				'idempotencyKey' => $idemKey,
			]);
			if (!$existingPayment instanceof B2bInvoicePayment || $existingPayment->getInvoiceId() !== $invoiceId) {
				throw new \DomainException('Idempotency key belongs to a different invoice.');
			}
			$inv = $this->entityManager->find(B2bInvoice::class, $invoiceId);
			if (!$inv instanceof B2bInvoice) {
				throw new \OutOfBoundsException('Invoice not found.');
			}

			return ['invoice' => $inv, 'payment' => $existingPayment, 'duplicate' => true, 'settled' => B2bInvoice::STATE_PAID === $inv->getState()];
		}

		if (!$result['duplicate']) {
			$inv = $result['invoice'];
			$this->auditRecorder->record(
				summary: sprintf('Recorded payment of %d %s on invoice %s', $amountMinor, $inv->getCurrencyCode(), $inv->getInvoiceNumber()),
				action: 'ecom_b2b_invoice_paid',
				objectType: 'ecommerce_b2b_invoices',
				objectId: $inv->getId(),
				actorType: null !== $recordedByUserId ? 'user' : 'system',
				siteId: $siteId,
			);
			if ($result['settled']) {
				$this->eventDispatcher?->dispatch(new PaymentStateChangedEvent(
					siteId: $siteId,
					orderId: $inv->getOrderId(),
					transactionId: (int) ($result['payment']->getId() ?? 0),
					fromState: 'awaiting_payment',
					toState: 'captured',
					amountMinor: $inv->getTotalMinor(),
					currencyCode: $inv->getCurrencyCode(),
					sourceType: 'b2b_invoice',
					sourceReference: $inv->getInvoiceNumber(),
				));
				$this->pipelineDispatcher?->dispatch(
					$siteId,
					'ecommerce.b2b.invoice_paid',
					['site_id' => $siteId, 'entity_id' => (int) ($inv->getId() ?? 0)],
				);
			}
		}

		return $result;
	}

	/**
	 * Idempotently voids an invoice and releases ONLY the unpaid balance from credit_used_minor.
	 */
	public function voidInvoice(int $siteId, int $invoiceId, ?string $reason = null, ?int $actorUserId = null): B2bInvoice
	{
		$releasedMinor = 0;
		$paidMinorAtVoid = 0;
		$invoice = $this->entityManager->wrapInTransaction(function () use ($siteId, $invoiceId, &$releasedMinor, &$paidMinorAtVoid): B2bInvoice {
			/** @var B2bInvoice|null $inv */
			$inv = $this->entityManager->find(B2bInvoice::class, $invoiceId, LockMode::PESSIMISTIC_WRITE);
			if (!$inv instanceof B2bInvoice || $inv->getSiteId() !== $siteId) {
				throw new \OutOfBoundsException('Invoice not found.');
			}
			if (B2bInvoice::STATE_VOID === $inv->getState()) {
				return $inv;
			}
			if (B2bInvoice::STATE_PAID === $inv->getState()) {
				throw new \DomainException('Cannot void a fully paid invoice; issue a credit memo or refund instead.');
			}

			$releasedMinor = $inv->getBalanceMinor();
			$paidMinorAtVoid = $inv->getPaidMinor();
			if (null !== $this->invoiceWorkflow && $this->invoiceWorkflow->can($inv, 'void')) {
				$this->invoiceWorkflow->apply($inv, 'void');
			} else {
				$inv->setState(B2bInvoice::STATE_VOID);
			}

			if ($releasedMinor > 0) {
				$conn = $this->entityManager->getConnection();
				$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
				$conn->executeStatement(
					sprintf('UPDATE %s.ecommerce_b2b_companies SET credit_used_minor = GREATEST(0, credit_used_minor - :amt), updated_at = NOW()::timestamptz(0) WHERE id = :companyId AND site_id = :siteId', $q),
					['amt' => $releasedMinor, 'companyId' => $inv->getCompanyId(), 'siteId' => $siteId],
				);
			}

			$this->entityManager->flush();

			return $inv;
		});

		$refundFlag = $paidMinorAtVoid > 0 ?
			sprintf(' [REFUND/CREDIT-MEMO REQUIRED: %d minor already paid]', $paidMinorAtVoid) :
			'';
		$this->auditRecorder->record(
			summary: sprintf('Voided invoice %s (released %d minor)%s%s', $invoice->getInvoiceNumber(), $releasedMinor, $refundFlag, null !== $reason && '' !== trim($reason) ? ': '.$reason : ''),
			action: 'ecom_b2b_invoice_voided',
			objectType: 'ecommerce_b2b_invoices',
			objectId: $invoice->getId(),
			actorType: null !== $actorUserId ? 'user' : 'system',
			siteId: $siteId,
		);

		return $invoice;
	}

	/**
	 * Voids the unpaid invoice associated with a cancelled order, if one exists.
	 */
	public function voidInvoiceForOrderIfPresent(int $siteId, int $orderId, string $reason = 'Order cancelled'): void
	{
		/** @var B2bInvoice|null $invoice */
		$invoice = $this->entityManager->getRepository(B2bInvoice::class)->findOneBy([
			'siteId' => $siteId,
			'orderId' => $orderId,
		]);
		if (!$invoice instanceof B2bInvoice || null === $invoice->getId()) {
			return;
		}
		if (in_array($invoice->getState(), [B2bInvoice::STATE_VOID, B2bInvoice::STATE_PAID], true)) {
			return;
		}
		$this->voidInvoice($siteId, $invoice->getId(), $reason, null);
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompanyMember;
use iikiti\Extension\EcommerceB2b\Entity\B2bOrderMeta;
use iikiti\Extension\EcommerceCore\Contract\ContextAwareOrderPlacementHookInterface;
use iikiti\Extension\EcommerceCore\Contract\OrderPlacementContext;

/**
 * Records B2bOrderMeta and issues a Net-Terms B2bInvoice atomically inside
 * OrderCreationService's DB transaction (priority 200 -> runs BEFORE inventory
 * hooks to honor the Global Lock Ordering Invariant).
 */
final readonly class B2bOrderPlacementHook implements ContextAwareOrderPlacementHookInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private B2bInvoiceService $invoiceService,
		private AuditRecorder $auditRecorder,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function getPriority(): int
	{
		return 200;
	}

	#[\Override]
	public function inOrderTransaction(OrderPlacementContext $context): array
	{
		$paymentMethod = is_string($context->metadata['paymentMethod'] ?? null) ? $context->metadata['paymentMethod'] : 'standard';
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(EcommerceB2bBundle::PLUGIN_SLUG)) {
			if ('net_terms' === $paymentMethod) {
				throw new \DomainException('Net payment terms are not enabled for this site.');
			}

			return [];
		}

		$companyId = $context->pricingContext->companyId;
		if (null === $companyId || null === $context->userId) {
			if ('net_terms' === $paymentMethod) {
				throw new \DomainException('Net payment terms require an active B2B company account.');
			}

			return [];
		}

		$poNumber = is_string($context->metadata['poNumber'] ?? null) && '' !== trim($context->metadata['poNumber']) ? trim($context->metadata['poNumber']) : null;
		$rfqId = is_int($context->metadata['rfqId'] ?? null) ? $context->metadata['rfqId'] : null;
		$approvalId = is_int($context->metadata['approvalRequestId'] ?? null) ? $context->metadata['approvalRequestId'] : null;
		$approvedByUserId = is_int($context->metadata['approvedByUserId'] ?? null) ? $context->metadata['approvedByUserId'] : null;

		$termsDays = 0;
		$invoiceMeta = [];
		if ('net_terms' === $paymentMethod) {
			/** @var B2bCompany|null $company */
			$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy([
				'id' => $companyId,
				'siteId' => $context->siteId,
			]);
			if (!$company instanceof B2bCompany || !$company->isActive() || !$company->isNetTermsEnabled()) {
				throw new \DomainException('Net terms are not enabled for this company.');
			}
			// Lock B2bCompanyMember (Step 5 of Global Lock Ordering Invariant) after B2bCompany.
			/** @var B2bCompanyMember|null $member */
			$member = $this->entityManager->getRepository(B2bCompanyMember::class)->findOneBy([
				'siteId' => $context->siteId,
				'companyId' => $companyId,
				'userId' => $context->userId,
				'status' => B2bCompanyMember::STATUS_ACTIVE,
			]);
			if (!$member instanceof B2bCompanyMember || !$member->isCanPlacePo()) {
				throw new \DomainException('Your buyer role is not permitted to place Purchase Orders.');
			}
			if (null !== $member->getId()) {
				$this->entityManager->lock($member, LockMode::PESSIMISTIC_WRITE);
			}
			if ($company->isPoRequired() && null === $poNumber) {
				throw new \DomainException('A Purchase Order (PO) number is required for this company.');
			}
			$termsDays = $company->getPaymentTermsDays();
			$grandTotalMinor = is_int($context->metadata['grandTotalMinor'] ?? null) ? $context->metadata['grandTotalMinor'] : $context->subtotalMinor;
			$discountMinor = is_int($context->metadata['discountMinor'] ?? null) ? $context->metadata['discountMinor'] : 0;
			$taxMinor = is_int($context->metadata['taxMinor'] ?? null) ? $context->metadata['taxMinor'] : 0;
			$shippingMinor = is_int($context->metadata['shippingMinor'] ?? null) ? $context->metadata['shippingMinor'] : 0;

			$invoice = $this->invoiceService->issueForOrderInTransaction(
				siteId: $context->siteId,
				orderId: $context->orderId,
				companyId: $companyId,
				poNumber: $poNumber,
				currencyCode: $context->currencyCode,
				paymentTermsDays: $termsDays,
				subtotalMinor: $context->subtotalMinor,
				discountMinor: $discountMinor,
				taxMinor: $taxMinor,
				shippingMinor: $shippingMinor,
				totalMinor: $grandTotalMinor,
			);
			$invoiceMeta = [
				'invoiceIssued' => true,
				'invoiceId' => $invoice->getId(),
				'invoiceNumber' => $invoice->getInvoiceNumber(),
				'dueAt' => $invoice->getDueAt()->format(\DateTimeInterface::ATOM),
				'poNumber' => $poNumber,
				'paymentTermsDays' => $termsDays,
			];
		}

		$orderMeta = new B2bOrderMeta(
			siteId: $context->siteId,
			orderId: $context->orderId,
			companyId: $companyId,
			orderedByUserId: $context->userId,
			poNumber: $poNumber,
			paymentTermsDays: $termsDays,
			approvedByUserId: $approvedByUserId,
			rfqId: $rfqId,
			approvalRequestId: $approvalId,
		);
		$this->entityManager->persist($orderMeta);
		$this->entityManager->flush();

		return $invoiceMeta;
	}

	#[\Override]
	public function postCommitOrderPlaced(OrderPlacementContext $context, array $transactionResult): void
	{
		if (($transactionResult['invoiceIssued'] ?? false) !== true) {
			return;
		}

		$this->auditRecorder->record(
			summary: sprintf('Issued B2B invoice %s for order %s', (string) ($transactionResult['invoiceNumber'] ?? ''), $context->orderNumber),
			action: 'ecom_b2b_invoice_issued',
			objectType: 'ecommerce_b2b_invoices',
			objectId: is_int($transactionResult['invoiceId'] ?? null) ? $transactionResult['invoiceId'] : null,
			siteId: $context->siteId,
		);
	}
}

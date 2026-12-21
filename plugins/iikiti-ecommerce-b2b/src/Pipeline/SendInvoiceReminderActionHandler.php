<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bInvoice;
use iikiti\Extension\EcommerceB2b\Mail\B2bEmailSenderProvider;

final readonly class SendInvoiceReminderActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private EmailSenderInterface $emailSender,
		private AuditRecorder $auditRecorder,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$invoiceId = is_numeric($context->inputs['invoice_id'] ?? null) ? (int) $context->inputs['invoice_id'] : 0;
		if ($invoiceId <= 0 || $context->siteId <= 0) {
			return PipelineNodeResult::throwError('invalid_input', 'A valid invoice_id and site context are required.');
		}

		/** @var B2bInvoice|null $invoice */
		$invoice = $this->entityManager->getRepository(B2bInvoice::class)->findOneBy([
			'id' => $invoiceId,
			'siteId' => $context->siteId,
		]);
		if (!$invoice instanceof B2bInvoice) {
			return PipelineNodeResult::throwError('invoice_not_found', 'Invoice not found for this site.');
		}
		if (in_array($invoice->getState(), [B2bInvoice::STATE_PAID, B2bInvoice::STATE_VOID], true)) {
			return PipelineNodeResult::continue(['sent' => false]);
		}

		/** @var B2bCompany|null $company */
		$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy([
			'id' => $invoice->getCompanyId(),
			'siteId' => $context->siteId,
		]);
		$billingEmail = $company?->getBillingEmail();
		if (null === $billingEmail || '' === $billingEmail) {
			return PipelineNodeResult::continue(['sent' => false]);
		}

		$now = new \DateTimeImmutable();
		$invoice->recordReminderSent($now);
		$this->entityManager->flush();

		$this->emailSender->send(
			B2bEmailSenderProvider::INVOICE_OVERDUE,
			$billingEmail,
			[
				'invoice_number' => $invoice->getInvoiceNumber(),
				'due_at' => $invoice->getDueAt()->format('Y-m-d'),
				'balance_formatted' => sprintf('%s %.2f', $invoice->getCurrencyCode(), $invoice->getBalanceMinor() / 100),
			],
			siteId: $context->siteId,
		);
		$this->auditRecorder->record(
			summary: sprintf('Pipeline sent reminder #%d for invoice %s', $invoice->getReminderCount(), $invoice->getInvoiceNumber()),
			action: 'ecom_b2b_invoice_reminded',
			objectType: 'ecommerce_b2b_invoices',
			objectId: $invoice->getId(),
			actorType: 'system',
			siteId: $context->siteId,
		);

		return PipelineNodeResult::continue(['sent' => true]);
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Scheduler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bInvoice;
use iikiti\Extension\EcommerceB2b\Mail\B2bEmailSenderProvider;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Daily batched task marking past-due Net-Terms invoices as overdue and dispatching
 * idempotent payment reminders via EmailSenderInterface.
 */
#[AsCronTask('0 6 * * *', jitter: 120)]
final readonly class CheckOverdueB2bInvoicesTask
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private EmailSenderInterface $emailSender,
		private AuditRecorder $auditRecorder,
		#[Target('ecommerce_b2b_invoice')]
		private ?WorkflowInterface $invoiceWorkflow = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	public function __invoke(): void
	{
		$now = new \DateTimeImmutable();
		$upcomingCutoff = $now->modify('+7 days');
		$qb = $this->entityManager->createQueryBuilder();
		/** @var list<B2bInvoice> $invoices */
		$invoices = $qb->
			select('i')->
			from(B2bInvoice::class, 'i')->
			where('i.state IN (:states)')->
			andWhere('i.dueAt <= :upcomingCutoff')->
			setParameter('states', [B2bInvoice::STATE_ISSUED, B2bInvoice::STATE_PARTIALLY_PAID, B2bInvoice::STATE_OVERDUE])->
			setParameter('upcomingCutoff', $upcomingCutoff)->
			orderBy('i.dueAt', 'ASC')->
			setMaxResults(200)->
			getQuery()->
			getResult();

		if ([] === $invoices) {
			return;
		}

		// Batch-load companies to avoid N+1 queries inside the reminder loop.
		$companyIds = array_values(array_unique(array_map(static fn (B2bInvoice $inv): int => $inv->getCompanyId(), $invoices)));
		$companiesById = [];
		if ([] !== $companyIds) {
			/** @var list<B2bCompany> $companies */
			$companies = $this->entityManager->getRepository(B2bCompany::class)->findBy(['id' => $companyIds]);
			foreach ($companies as $company) {
				$cid = $company->getId();
				if (null !== $cid) {
					$companiesById[(int) $cid] = $company;
				}
			}
		}

		foreach ($invoices as $invoice) {
			$dueAt = $invoice->getDueAt();
			$isPastDue = $dueAt < $now;

			if ($isPastDue && B2bInvoice::STATE_OVERDUE !== $invoice->getState()) {
				if (null !== $this->invoiceWorkflow && $this->invoiceWorkflow->can($invoice, 'mark_overdue')) {
					$this->invoiceWorkflow->apply($invoice, 'mark_overdue');
				} else {
					$invoice->setState(B2bInvoice::STATE_OVERDUE);
				}
				$this->entityManager->flush();
				$this->pipelineDispatcher?->dispatch(
					$invoice->getSiteId(),
					'ecommerce.b2b.invoice_overdue',
					['site_id' => $invoice->getSiteId(), 'entity_id' => (int) ($invoice->getId() ?? 0)],
				);
			}

			// Determine milestone eligibility: -7d, 0d, +7d, +30d.
			$daysFromDue = (int) $dueAt->diff($now)->format('%r%a');
			$milestoneCount = match (true) {
				$daysFromDue >= 30 => 4,
				$daysFromDue >= 7 => 3,
				$daysFromDue >= 0 => 2,
				$daysFromDue >= -7 => 1,
				default => 0,
			};
			if ($milestoneCount <= $invoice->getReminderCount()) {
				continue;
			}

			$lastReminder = $invoice->getLastReminderSentAt();
			if (null !== $lastReminder && $lastReminder > $now->modify('-1 day')) {
				continue;
			}

			$company = $companiesById[$invoice->getCompanyId()] ?? null;
			$billingEmail = null !== $company && $company->getSiteId() === $invoice->getSiteId() ?
				$company->getBillingEmail() :
				null;

			$invoice->recordReminderSent($now);
			$this->entityManager->flush();

			if (null !== $billingEmail && '' !== $billingEmail) {
				$this->emailSender->send(
					B2bEmailSenderProvider::INVOICE_OVERDUE,
					$billingEmail,
					[
						'invoice_number' => $invoice->getInvoiceNumber(),
						'due_at' => $dueAt->format('Y-m-d'),
						'balance_formatted' => sprintf('%s %.2f', $invoice->getCurrencyCode(), $invoice->getBalanceMinor() / 100),
					],
					siteId: $invoice->getSiteId(),
				);
			}

			$this->auditRecorder->record(
				summary: sprintf('Sent %s reminder #%d for invoice %s', $isPastDue ? 'overdue' : 'upcoming due', $invoice->getReminderCount(), $invoice->getInvoiceNumber()),
				action: 'ecom_b2b_invoice_reminded',
				objectType: 'ecommerce_b2b_invoices',
				objectId: $invoice->getId(),
				actorType: 'system',
				siteId: $invoice->getSiteId(),
			);
		}
	}
}

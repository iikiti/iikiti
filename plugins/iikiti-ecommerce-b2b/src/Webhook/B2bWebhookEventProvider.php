<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Webhook;

use iikiti\CMS\Webhook\WebhookEventDescriptor;
use iikiti\CMS\Webhook\WebhookEventProviderInterface;

final readonly class B2bWebhookEventProvider implements WebhookEventProviderInterface
{
	#[\Override]
	public function getWebhookEvents(): array
	{
		return [
			new WebhookEventDescriptor('ecommerce.b2b.company_approved', 'E-Commerce B2B', 'Company Approved', 'Fired when a B2B application is approved and a company account is provisioned.', ['company_id' => 10, 'code' => 'acme-supply-1']),
			new WebhookEventDescriptor('ecommerce.b2b.approval_requested', 'E-Commerce B2B', 'Purchase Approval Requested', 'Fired when a buyer order exceeds an approval threshold.', ['approval_id' => 42, 'company_id' => 10, 'estimated_total_minor' => 500000]),
			new WebhookEventDescriptor('ecommerce.b2b.approval_decided', 'E-Commerce B2B', 'Purchase Approval Decided', 'Fired when a purchase approval is approved or rejected.', ['approval_id' => 42, 'state' => 'converted']),
			new WebhookEventDescriptor('ecommerce.b2b.rfq_submitted', 'E-Commerce B2B', 'RFQ Submitted', 'Fired when a buyer submits a Request for Quote.', ['rfq_id' => 5, 'rfq_number' => 'RFQ-1001']),
			new WebhookEventDescriptor('ecommerce.b2b.rfq_quoted', 'E-Commerce B2B', 'RFQ Quoted', 'Fired when a seller sends a quote for an RFQ.', ['rfq_id' => 5, 'rfq_number' => 'RFQ-1001', 'total_minor' => 250000]),
			new WebhookEventDescriptor('ecommerce.b2b.rfq_converted', 'E-Commerce B2B', 'RFQ Converted', 'Fired when an accepted RFQ converts to an order.', ['rfq_id' => 5, 'order_id' => 1001]),
			new WebhookEventDescriptor('ecommerce.b2b.invoice_issued', 'E-Commerce B2B', 'Invoice Issued', 'Fired when a Net-Terms B2B invoice is issued.', ['invoice_id' => 9, 'invoice_number' => 'B2B-INV-1001', 'total_minor' => 250000]),
			new WebhookEventDescriptor('ecommerce.b2b.invoice_overdue', 'E-Commerce B2B', 'Invoice Overdue', 'Fired when an unpaid B2B invoice passes its due date.', ['invoice_id' => 9, 'invoice_number' => 'B2B-INV-1001', 'balance_minor' => 250000]),
			new WebhookEventDescriptor('ecommerce.b2b.invoice_paid', 'E-Commerce B2B', 'Invoice Paid', 'Fired when a B2B invoice reaches zero balance.', ['invoice_id' => 9, 'invoice_number' => 'B2B-INV-1001']),
		];
	}
}

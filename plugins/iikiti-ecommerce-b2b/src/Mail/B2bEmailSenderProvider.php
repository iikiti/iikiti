<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;

final class B2bEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string INVOICE_OVERDUE = 'b2b_invoice_overdue';
	public const string APPROVAL_REQUESTED = 'b2b_approval_requested';
	public const string RFQ_QUOTED = 'b2b_rfq_quoted';
	public const string APPLICATION_APPROVED = 'b2b_application_approved';

	#[\Override]
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::INVOICE_OVERDUE,
				label: 'B2B Invoice Reminder / Overdue',
				ownerPlugin: EcommerceB2bBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'invoice_number' => ['type' => 'string', 'label' => 'Invoice Number', 'required' => true],
					'due_at' => ['type' => 'string', 'label' => 'Due Date', 'required' => true],
					'balance_formatted' => ['type' => 'string', 'label' => 'Balance Due', 'required' => true],
				],
				defaultSubject: 'Invoice {{ invoice_number }} payment reminder',
				defaultTextTemplate: '@EcommerceB2b/mail/invoice_reminder.txt.twig',
				sampleContext: ['invoice_number' => 'B2B-INV-1001', 'due_at' => '2026-12-31', 'balance_formatted' => 'USD 1,250.00'],
			),
			new EmailSenderDescriptor(
				key: self::APPROVAL_REQUESTED,
				label: 'B2B Purchase Approval Requested',
				ownerPlugin: EcommerceB2bBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: true,
				variables: [
					'approval_id' => ['type' => 'string', 'label' => 'Approval ID', 'required' => true],
					'total_formatted' => ['type' => 'string', 'label' => 'Estimated Total', 'required' => true],
				],
				defaultSubject: 'Approval required for purchase request #{{ approval_id }}',
				defaultTextTemplate: '@EcommerceB2b/mail/approval_requested.txt.twig',
				sampleContext: ['approval_id' => '42', 'total_formatted' => 'USD 5,000.00'],
			),
			new EmailSenderDescriptor(
				key: self::RFQ_QUOTED,
				label: 'B2B RFQ Quote Ready',
				ownerPlugin: EcommerceB2bBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'rfq_number' => ['type' => 'string', 'label' => 'RFQ Number', 'required' => true],
				],
				defaultSubject: 'Your quote {{ rfq_number }} is ready',
				defaultTextTemplate: '@EcommerceB2b/mail/rfq_quoted.txt.twig',
				sampleContext: ['rfq_number' => 'RFQ-1001'],
			),
			new EmailSenderDescriptor(
				key: self::APPLICATION_APPROVED,
				label: 'B2B Account Application Approved',
				ownerPlugin: EcommerceB2bBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: true,
				variables: [
					'company_name' => ['type' => 'string', 'label' => 'Company Name', 'required' => true],
				],
				defaultSubject: 'Your wholesale account for {{ company_name }} has been approved',
				defaultTextTemplate: '@EcommerceB2b/mail/application_approved.txt.twig',
				sampleContext: ['company_name' => 'Acme Supply Co.'],
			),
		];
	}
}

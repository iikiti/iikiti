<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;

final class BrandPortalEmailSenderProvider implements EmailSenderProviderInterface
{
	public const SENDER_REQUEST_ADMIN = 'brand_portal.download_request_admin';
	public const SENDER_REQUEST_APPROVED = 'brand_portal.download_approved';
	public const SENDER_REQUEST_REJECTED = 'brand_portal.download_rejected';

	/**
	 * @return list<EmailSenderDescriptor>
	 */
	#[\Override]
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::SENDER_REQUEST_ADMIN,
				label: 'Brand Portal: Download Request (Admin Notification)',
				ownerPlugin: 'iikiti-brand-portal',
				category: EmailCategory::System,
				critical: false,
				variables: [
					'requesterName' => ['type' => 'string', 'label' => 'Requester Name', 'required' => true],
					'requesterEmail' => ['type' => 'string', 'label' => 'Requester Email', 'required' => true],
					'usageReason' => ['type' => 'string', 'label' => 'Usage Reason', 'required' => true],
					'presetKey' => ['type' => 'string', 'label' => 'Preset Key', 'required' => false],
				],
				defaultSubject: 'New Brand Portal download request from {{ requesterName }}',
				defaultTextTemplate: '@BrandPortal/email/request_admin.txt.twig',
				sampleContext: [
					'requesterName' => 'Ada Lovelace',
					'requesterEmail' => 'ada@example.com',
					'usageReason' => 'Press kit article',
					'presetKey' => 'original',
				],
			),
			new EmailSenderDescriptor(
				key: self::SENDER_REQUEST_APPROVED,
				label: 'Brand Portal: Download Request Approved',
				ownerPlugin: 'iikiti-brand-portal',
				category: EmailCategory::Transactional,
				critical: true,
				variables: [
					'requesterName' => ['type' => 'string', 'label' => 'Requester Name', 'required' => true],
					'downloadUrl' => ['type' => 'string', 'label' => 'Expiring Download URL', 'required' => true],
					'expiresAt' => ['type' => 'string', 'label' => 'Expiration Timestamp', 'required' => true],
					'maxDownloads' => ['type' => 'int', 'label' => 'Max Downloads', 'required' => true],
				],
				defaultSubject: 'Your Brand Portal download request has been approved',
				defaultTextTemplate: '@BrandPortal/email/request_approved.txt.twig',
				sampleContext: [
					'requesterName' => 'Ada Lovelace',
					'downloadUrl' => 'https://example.com/api/public/brand-portal/grants/demo/download',
					'expiresAt' => '2026-12-30 12:00 UTC',
					'maxDownloads' => 3,
				],
			),
			new EmailSenderDescriptor(
				key: self::SENDER_REQUEST_REJECTED,
				label: 'Brand Portal: Download Request Rejected',
				ownerPlugin: 'iikiti-brand-portal',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'requesterName' => ['type' => 'string', 'label' => 'Requester Name', 'required' => true],
					'reviewNotes' => ['type' => 'string', 'label' => 'Review Notes', 'required' => false],
				],
				defaultSubject: 'Update on your Brand Portal download request',
				defaultTextTemplate: '@BrandPortal/email/request_rejected.txt.twig',
				sampleContext: [
					'requesterName' => 'Ada Lovelace',
					'reviewNotes' => 'Please clarify intended publication.',
				],
			),
		];
	}
}

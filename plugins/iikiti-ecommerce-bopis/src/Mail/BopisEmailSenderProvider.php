<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;

final class BopisEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string PICKUP_CONFIRMED = 'bopis_pickup_confirmed';
	public const string PICKUP_READY = 'bopis_pickup_ready';
	public const string PICKUP_COMPLETED = 'bopis_pickup_completed';
	public const string PICKUP_EXPIRED = 'bopis_pickup_expired';
	public const string POS_RECEIPT = 'pos_receipt';

	#[\Override]
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::PICKUP_CONFIRMED,
				label: 'BOPIS Pickup Order Confirmed',
				ownerPlugin: EcommerceBopisBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: true,
				variables: [
					'order_number' => ['type' => 'string', 'label' => 'Order Number', 'required' => true],
					'pickup_code' => ['type' => 'string', 'label' => 'Pickup Verification Code', 'required' => true],
					'pickup_window_start' => ['type' => 'string', 'label' => 'Pickup Window Start', 'required' => false],
					'pickup_window_end' => ['type' => 'string', 'label' => 'Pickup Window End', 'required' => false],
				],
				defaultSubject: 'Pickup order {{ order_number }} confirmed',
				defaultTextTemplate: '@EcommerceBopis/mail/bopis_pickup_confirmed.txt.twig',
				sampleContext: [
					'order_number' => 'ORD-1001',
					'pickup_code' => '7K9M2P4Q',
					'pickup_window_start' => '2026-12-20 10:00',
					'pickup_window_end' => '2026-12-20 10:30',
				],
			),
			new EmailSenderDescriptor(
				key: self::PICKUP_READY,
				label: 'BOPIS Order Ready for Pickup',
				ownerPlugin: EcommerceBopisBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: true,
				variables: [
					'order_number' => ['type' => 'string', 'label' => 'Order Number', 'required' => true],
					'expires_at' => ['type' => 'string', 'label' => 'Hold Expires At', 'required' => false],
				],
				defaultSubject: 'Order {{ order_number }} is ready for pickup',
				defaultTextTemplate: '@EcommerceBopis/mail/bopis_pickup_ready.txt.twig',
				sampleContext: [
					'order_number' => 'ORD-1001',
					'expires_at' => '2026-12-27 17:00',
				],
			),
			new EmailSenderDescriptor(
				key: self::PICKUP_COMPLETED,
				label: 'BOPIS Pickup Completed',
				ownerPlugin: EcommerceBopisBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'order_number' => ['type' => 'string', 'label' => 'Order Number', 'required' => true],
				],
				defaultSubject: 'Thank you for picking up order {{ order_number }}',
				defaultTextTemplate: '@EcommerceBopis/mail/bopis_pickup_completed.txt.twig',
				sampleContext: ['order_number' => 'ORD-1001'],
			),
			new EmailSenderDescriptor(
				key: self::PICKUP_EXPIRED,
				label: 'BOPIS Pickup Hold Expired',
				ownerPlugin: EcommerceBopisBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'order_number' => ['type' => 'string', 'label' => 'Order Number', 'required' => true],
				],
				defaultSubject: 'Pickup hold expired for order {{ order_number }}',
				defaultTextTemplate: '@EcommerceBopis/mail/bopis_pickup_expired.txt.twig',
				sampleContext: ['order_number' => 'ORD-1001'],
			),
			new EmailSenderDescriptor(
				key: self::POS_RECEIPT,
				label: 'POS Receipt',
				ownerPlugin: EcommerceBopisBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'order_number' => ['type' => 'string', 'label' => 'Order Number', 'required' => true],
					'total_formatted' => ['type' => 'string', 'label' => 'Total Amount', 'required' => true],
				],
				defaultSubject: 'Receipt for order {{ order_number }}',
				defaultTextTemplate: '@EcommerceBopis/mail/pos_receipt.txt.twig',
				sampleContext: [
					'order_number' => 'ORD-1002',
					'total_formatted' => 'USD 42.50',
				],
			),
		];
	}
}

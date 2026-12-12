<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;

final class EcommerceCheckoutEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string ORDER_CONFIRMATION = 'ecommerce.order_confirmation';
	public const string ORDER_SHIPPED = 'ecommerce.order_shipped';
	public const string ORDER_REFUNDED = 'ecommerce.order_refunded';

	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::ORDER_CONFIRMATION,
				label: 'Order Confirmation',
				ownerPlugin: 'iikiti-ecommerce-checkout',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'orderNumber' => ['type' => 'string', 'label' => 'Order Number', 'required' => true],
					'totalFormatted' => ['type' => 'string', 'label' => 'Order Total', 'required' => true],
					'orderState' => ['type' => 'string', 'label' => 'Order State', 'required' => true],
				],
				defaultSubject: 'Order confirmation #{{ orderNumber }}',
				defaultTextTemplate: 'mail/ecommerce/order_confirmation.txt.twig',
				sampleContext: [
					'orderNumber' => 'ORD-2026-0001',
					'totalFormatted' => 'USD 49.99',
					'orderState' => 'paid',
				],
			),
			new EmailSenderDescriptor(
				key: self::ORDER_SHIPPED,
				label: 'Order Shipped',
				ownerPlugin: 'iikiti-ecommerce-checkout',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'orderNumber' => ['type' => 'string', 'label' => 'Order Number', 'required' => true],
					'orderState' => ['type' => 'string', 'label' => 'Order State', 'required' => true],
				],
				defaultSubject: 'Your order #{{ orderNumber }} has shipped',
				defaultTextTemplate: 'mail/ecommerce/order_shipped.txt.twig',
				sampleContext: [
					'orderNumber' => 'ORD-2026-0001',
					'orderState' => 'shipped',
				],
			),
			new EmailSenderDescriptor(
				key: self::ORDER_REFUNDED,
				label: 'Order Refunded',
				ownerPlugin: 'iikiti-ecommerce-checkout',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'orderNumber' => ['type' => 'string', 'label' => 'Order Number', 'required' => true],
					'totalFormatted' => ['type' => 'string', 'label' => 'Order Total', 'required' => true],
				],
				defaultSubject: 'Refund processed for order #{{ orderNumber }}',
				defaultTextTemplate: 'mail/ecommerce/order_refunded.txt.twig',
				sampleContext: [
					'orderNumber' => 'ORD-2026-0001',
					'totalFormatted' => 'USD 49.99',
				],
			),
		];
	}
}

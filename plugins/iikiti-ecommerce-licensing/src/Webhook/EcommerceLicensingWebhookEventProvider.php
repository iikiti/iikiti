<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Webhook;

use iikiti\CMS\Webhook\WebhookEventDescriptor;
use iikiti\CMS\Webhook\WebhookEventProviderInterface;

final readonly class EcommerceLicensingWebhookEventProvider implements WebhookEventProviderInterface
{
	#[\Override]
	public function getWebhookEvents(): array
	{
		$example = [
			'license_id' => 101,
			'policy_id' => 5,
			'order_id' => 1001,
			'key_last4' => 'ABCD',
			'state' => 'active',
			'active_seats_count' => 1,
			'max_seats' => 3,
		];

		return [
			new WebhookEventDescriptor('ecommerce.license.issued', 'E-Commerce Licensing', 'License Issued', 'Fired when a software license is issued (never includes raw keys).', $example),
			new WebhookEventDescriptor('ecommerce.license.activated', 'E-Commerce Licensing', 'License Activated', 'Fired when a device seat is activated on a license.', $example),
			new WebhookEventDescriptor('ecommerce.license.deactivated', 'E-Commerce Licensing', 'License Deactivated', 'Fired when a device seat is deactivated from a license.', $example),
			new WebhookEventDescriptor('ecommerce.license.suspended', 'E-Commerce Licensing', 'License Suspended', 'Fired when a license is suspended.', $example),
			new WebhookEventDescriptor('ecommerce.license.revoked', 'E-Commerce Licensing', 'License Revoked', 'Fired when a license is revoked.', $example),
			new WebhookEventDescriptor('ecommerce.license.expired', 'E-Commerce Licensing', 'License Expired', 'Fired when a license reaches expiration.', $example),
		];
	}
}

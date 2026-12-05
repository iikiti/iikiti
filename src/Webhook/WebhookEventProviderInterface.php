<?php

declare(strict_types=1);

namespace iikiti\CMS\Webhook;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point allowing core and plugins to advertise outbound webhook event
 * types without coupling to the `iikiti-webhooks` plugin.
 */
#[AutoconfigureTag('iikiti.webhook.event_provider')]
interface WebhookEventProviderInterface
{
	/**
	 * @return list<WebhookEventDescriptor>
	 */
	public function getWebhookEvents(): array;
}

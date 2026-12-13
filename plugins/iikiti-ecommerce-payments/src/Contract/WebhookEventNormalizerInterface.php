<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Normalizes gateway-specific webhook payloads (including multi-item batches like Adyen)
 * into a uniform NormalizedWebhookBatch for idempotent persistence and async processing.
 */
#[AutoconfigureTag('iikiti.ecommerce.webhook_normalizer')]
interface WebhookEventNormalizerInterface
{
	public function getGatewayCode(): string;

	public function normalize(Request $request): ?NormalizedWebhookBatch;
}

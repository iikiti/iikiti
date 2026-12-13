<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayPal\Webhook;

use iikiti\Extension\EcommercePayments\Contract\NormalizedWebhookBatch;
use iikiti\Extension\EcommercePayments\Contract\NormalizedWebhookEvent;
use iikiti\Extension\EcommercePayments\Contract\WebhookEventNormalizerInterface;
use Symfony\Component\HttpFoundation\Request;

final readonly class PayPalWebhookNormalizer implements WebhookEventNormalizerInterface
{
	#[\Override]
	public function getGatewayCode(): string
	{
		return 'paypal';
	}

	#[\Override]
	public function normalize(Request $request): ?NormalizedWebhookBatch
	{
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload) || !is_string($payload['id'] ?? null) || !is_string($payload['event_type'] ?? null)) {
			return null;
		}

		return new NormalizedWebhookBatch([
			new NormalizedWebhookEvent($payload['id'], $payload['event_type'], $payload),
		]);
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSquare\Webhook;

use iikiti\Extension\EcommercePayments\Contract\NormalizedWebhookBatch;
use iikiti\Extension\EcommercePayments\Contract\NormalizedWebhookEvent;
use iikiti\Extension\EcommercePayments\Contract\WebhookEventNormalizerInterface;
use Symfony\Component\HttpFoundation\Request;

final readonly class SquareWebhookNormalizer implements WebhookEventNormalizerInterface
{
	#[\Override]
	public function getGatewayCode(): string
	{
		return 'square';
	}

	#[\Override]
	public function normalize(Request $request): ?NormalizedWebhookBatch
	{
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload) || !is_string($payload['event_id'] ?? null) || !is_string($payload['type'] ?? null)) {
			return null;
		}

		return new NormalizedWebhookBatch([
			new NormalizedWebhookEvent($payload['event_id'], $payload['type'], $payload),
		]);
	}
}

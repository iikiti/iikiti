<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAdyen\Webhook;

use iikiti\Extension\EcommercePayments\Contract\NormalizedWebhookBatch;
use iikiti\Extension\EcommercePayments\Contract\NormalizedWebhookEvent;
use iikiti\Extension\EcommercePayments\Contract\WebhookEventNormalizerInterface;
use Symfony\Component\HttpFoundation\Request;

final readonly class AdyenWebhookNormalizer implements WebhookEventNormalizerInterface
{
	#[\Override]
	public function getGatewayCode(): string
	{
		return 'adyen';
	}

	#[\Override]
	public function normalize(Request $request): ?NormalizedWebhookBatch
	{
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload) || !is_array($payload['notificationItems'] ?? null) || [] === $payload['notificationItems']) {
			return null;
		}

		$events = [];
		foreach ($payload['notificationItems'] as $wrapper) {
			if (!is_array($wrapper) || !is_array($wrapper['NotificationRequestItem'] ?? null)) {
				return null;
			}
			$item = $wrapper['NotificationRequestItem'];
			$pspRef = $item['pspReference'] ?? null;
			$eventCode = $item['eventCode'] ?? null;
			if (!is_string($pspRef) || '' === $pspRef || !is_string($eventCode) || '' === $eventCode) {
				return null;
			}
			$events[] = new NormalizedWebhookEvent($pspRef.':'.$eventCode, $eventCode, $item);
		}

		return new NormalizedWebhookBatch(
			events: $events,
			ackBody: '[accepted]',
			ackStatus: 200,
		);
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\MailSendGrid\Webhook;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Webhook\BatchDeliveryWebhookVerifierInterface;
use iikiti\Extension\Communications\Webhook\DeliveryWebhookEvent;
use iikiti\Extension\Communications\Webhook\WebhookVerificationException;
use iikiti\Extension\MailSendGrid\Transport\SendGridTransportProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies SendGrid Signed Event Webhooks (ECDSA SHA-256) and parses full event batches.
 */
final class SendGridWebhookVerifier implements BatchDeliveryWebhookVerifierInterface
{
	private const int REPLAY_WINDOW_SECONDS = 300;

	public function supportsProvider(string $provider): bool
	{
		return SendGridTransportProvider::KEY === $provider;
	}

	public function verifyAndParse(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): DeliveryWebhookEvent {
		$events = $this->verifyAndParseBatch($request, $transport, $signingSecrets, $now);

		return $events[0] ?? throw new WebhookVerificationException('No actionable SendGrid webhook events in payload.');
	}

	public function verifyAndParseBatch(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): array {
		if ([] === $signingSecrets) {
			throw new WebhookVerificationException('No SendGrid ECDSA public key configured.');
		}

		$sigHeader = $request->headers->get('X-Twilio-Email-Event-Webhook-Signature') ?? '';
		$tsHeader = $request->headers->get('X-Twilio-Email-Event-Webhook-Timestamp') ?? '';
		if ('' === $sigHeader || '' === $tsHeader || !ctype_digit($tsHeader)) {
			throw new WebhookVerificationException('Missing or invalid SendGrid webhook signature headers.');
		}

		$ts = (int) $tsHeader;
		$current = $now ?? time();
		if (abs($current - $ts) > self::REPLAY_WINDOW_SECONDS) {
			throw new WebhookVerificationException('SendGrid webhook timestamp outside replay window.');
		}

		$signature = base64_decode($sigHeader, true);
		if (false === $signature) {
			throw new WebhookVerificationException('Malformed SendGrid webhook signature encoding.');
		}

		$payloadToVerify = $tsHeader.$request->getContent();
		$verified = false;
		foreach ($signingSecrets as $rawKey) {
			$pem = str_contains($rawKey, 'BEGIN PUBLIC KEY') ?
				$rawKey :
				"-----BEGIN PUBLIC KEY-----\n".chunk_split(trim($rawKey), 64, "\n")."-----END PUBLIC KEY-----\n";
			$pubKey = openssl_pkey_get_public($pem);
			if (false !== $pubKey && 1 === openssl_verify($payloadToVerify, $signature, $pubKey, OPENSSL_ALGO_SHA256)) {
				$verified = true;
				break;
			}
		}

		if (!$verified) {
			throw new WebhookVerificationException('Invalid SendGrid ECDSA signature.');
		}

		try {
			$items = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new WebhookVerificationException('Malformed SendGrid JSON payload.', 0, $e);
		}

		if (!is_array($items)) {
			throw new WebhookVerificationException('Invalid SendGrid payload.');
		}

		$events = [];
		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}
			$rawEvent = is_string($item['event'] ?? null) ? strtolower($item['event']) : '';
			$eventType = match ($rawEvent) {
				'delivered' => DeliveryWebhookEvent::TYPE_DELIVERED,
				'bounce', 'dropped' => DeliveryWebhookEvent::TYPE_BOUNCE_HARD,
				'deferred' => DeliveryWebhookEvent::TYPE_BOUNCE_SOFT,
				'spamreport' => DeliveryWebhookEvent::TYPE_COMPLAINT,
				'unsubscribe', 'group_unsubscribe' => DeliveryWebhookEvent::TYPE_UNSUBSCRIBE,
				default => null,
			};
			if (null === $eventType) {
				continue;
			}

			$eventId = is_string($item['sg_event_id'] ?? null) ? $item['sg_event_id'] : '';
			$msgId = is_string($item['sg_message_id'] ?? null) ? explode('.', $item['sg_message_id'])[0] : null;
			if ('' === $eventId && null === $msgId) {
				continue;
			}
			$occurredTs = is_numeric($item['timestamp'] ?? null) ? (int) $item['timestamp'] : $ts;

			$events[] = new DeliveryWebhookEvent(
				providerEventId: '' !== $eventId ? $eventId : $rawEvent.':'.$msgId.':'.$occurredTs,
				eventType: $eventType,
				providerMessageId: $msgId,
				recipientEmail: is_string($item['email'] ?? null) ? $item['email'] : null,
				occurredAt: new \DateTimeImmutable('@'.$occurredTs),
				meta: ['event' => $rawEvent],
			);
		}

		return $events;
	}
}

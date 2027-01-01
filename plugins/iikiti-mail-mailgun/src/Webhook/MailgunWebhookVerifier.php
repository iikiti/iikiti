<?php

declare(strict_types=1);

namespace iikiti\Extension\MailMailgun\Webhook;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Webhook\BatchDeliveryWebhookVerifierInterface;
use iikiti\Extension\Communications\Webhook\DeliveryWebhookEvent;
use iikiti\Extension\Communications\Webhook\WebhookVerificationException;
use iikiti\Extension\MailMailgun\Transport\MailgunTransportProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies Mailgun webhooks signed with HMAC-SHA256 (`signature.timestamp . signature.token`).
 * Uses single-use `mg:{token}` as providerEventId to prevent replay with forged unsigned event-data.
 */
final class MailgunWebhookVerifier implements BatchDeliveryWebhookVerifierInterface
{
	private const int REPLAY_WINDOW_SECONDS = 300;

	public function supportsProvider(string $provider): bool
	{
		return MailgunTransportProvider::KEY === $provider;
	}

	public function verifyAndParse(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): DeliveryWebhookEvent {
		$events = $this->verifyAndParseBatch($request, $transport, $signingSecrets, $now);

		return $events[0] ?? throw new WebhookVerificationException('No actionable Mailgun webhook event in payload.');
	}

	public function verifyAndParseBatch(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): array {
		if ([] === $signingSecrets) {
			throw new WebhookVerificationException('No Mailgun webhook signing key configured.');
		}

		try {
			$payload = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new WebhookVerificationException('Malformed Mailgun JSON payload.', 0, $e);
		}

		if (!is_array($payload)) {
			throw new WebhookVerificationException('Invalid Mailgun payload.');
		}

		$sig = is_array($payload['signature'] ?? null) ? $payload['signature'] : [];
		$timestamp = isset($sig['timestamp']) && is_scalar($sig['timestamp']) ? (string) $sig['timestamp'] : '';
		$token = is_string($sig['token'] ?? null) ? $sig['token'] : '';
		$signature = is_string($sig['signature'] ?? null) ? $sig['signature'] : '';
		if ('' === $timestamp || '' === $token || '' === $signature || !ctype_digit($timestamp)) {
			throw new WebhookVerificationException('Missing or invalid Mailgun signature block.');
		}

		$ts = (int) $timestamp;
		$current = $now ?? time();
		if (abs($current - $ts) > self::REPLAY_WINDOW_SECONDS) {
			throw new WebhookVerificationException('Mailgun webhook timestamp outside replay window.');
		}

		$verified = false;
		foreach ($signingSecrets as $secret) {
			$expected = hash_hmac('sha256', $timestamp.$token, $secret);
			if (hash_equals($expected, $signature)) {
				$verified = true;
				break;
			}
		}

		if (!$verified) {
			throw new WebhookVerificationException('Invalid Mailgun webhook signature.');
		}

		$data = is_array($payload['event-data'] ?? null) ? $payload['event-data'] : [];
		$rawEvent = is_string($data['event'] ?? null) ? strtolower($data['event']) : '';
		$severity = is_string($data['severity'] ?? null) ? strtolower($data['severity']) : 'permanent';

		$eventType = match ($rawEvent) {
			'delivered' => DeliveryWebhookEvent::TYPE_DELIVERED,
			'failed' => 'temporary' === $severity ? DeliveryWebhookEvent::TYPE_BOUNCE_SOFT : DeliveryWebhookEvent::TYPE_BOUNCE_HARD,
			'complained' => DeliveryWebhookEvent::TYPE_COMPLAINT,
			'unsubscribed' => DeliveryWebhookEvent::TYPE_UNSUBSCRIBE,
			default => null,
		};
		if (null === $eventType) {
			return [];
		}

		$headers = is_array($data['message']['headers'] ?? null) ? $data['message']['headers'] : [];
		$msgId = is_string($headers['message-id'] ?? null) ? trim($headers['message-id'], '<>') : null;

		return [
			new DeliveryWebhookEvent(
				providerEventId: 'mg:'.$token,
				eventType: $eventType,
				providerMessageId: $msgId,
				recipientEmail: is_string($data['recipient'] ?? null) ? $data['recipient'] : null,
				occurredAt: new \DateTimeImmutable('@'.$ts),
				meta: ['event' => $rawEvent, 'severity' => $severity, 'eventId' => is_string($data['id'] ?? null) ? $data['id'] : null],
			),
		];
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\MailPostmark\Webhook;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Webhook\BatchDeliveryWebhookVerifierInterface;
use iikiti\Extension\Communications\Webhook\DeliveryWebhookEvent;
use iikiti\Extension\Communications\Webhook\WebhookVerificationException;
use Symfony\Component\HttpFoundation\Request;

final class PostmarkWebhookVerifier implements BatchDeliveryWebhookVerifierInterface
{
	public function supportsProvider(string $provider): bool
	{
		return EmailTransport::PROVIDER_POSTMARK === $provider;
	}

	public function verifyAndParse(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): DeliveryWebhookEvent {
		$events = $this->verifyAndParseBatch($request, $transport, $signingSecrets, $now);

		return $events[0] ?? throw new WebhookVerificationException('No actionable Postmark webhook event in payload.');
	}

	public function verifyAndParseBatch(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): array {
		if ([] === $signingSecrets) {
			throw new WebhookVerificationException('No Postmark webhook secrets configured.');
		}

		$authHeader = $request->headers->get('Authorization') ?? '';
		if (!str_starts_with($authHeader, 'Basic ')) {
			throw new WebhookVerificationException('Missing Basic Authorization header.');
		}

		$decodedCreds = base64_decode(substr($authHeader, 6), true);
		if (false === $decodedCreds) {
			throw new WebhookVerificationException('Malformed Basic Authorization header.');
		}

		$matched = false;
		foreach ($signingSecrets as $secret) {
			if (hash_equals($secret, $decodedCreds)) {
				$matched = true;
				break;
			}
		}
		if (!$matched) {
			throw new WebhookVerificationException('Invalid Postmark webhook credentials.');
		}

		try {
			$data = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new WebhookVerificationException('Malformed JSON payload.', 0, $e);
		}

		if (!is_array($data)) {
			throw new WebhookVerificationException('Invalid Postmark payload.');
		}

		$recordType = is_string($data['RecordType'] ?? null) ? $data['RecordType'] : '';
		$messageId = is_string($data['MessageID'] ?? null) ? $data['MessageID'] : null;
		$eventIdPart = isset($data['ID']) && is_scalar($data['ID']) ? (string) $data['ID'] : ($messageId ?? '');
		if ('' === $recordType || '' === $eventIdPart) {
			throw new WebhookVerificationException('Missing RecordType or event identifier.');
		}

		$eventType = match ($recordType) {
			'Delivery' => DeliveryWebhookEvent::TYPE_DELIVERED,
			'SpamComplaint' => DeliveryWebhookEvent::TYPE_COMPLAINT,
			'Bounce' => 'HardBounce' === ($data['Type'] ?? null) ?
				DeliveryWebhookEvent::TYPE_BOUNCE_HARD :
				DeliveryWebhookEvent::TYPE_BOUNCE_SOFT,
			default => null,
		};
		if (null === $eventType) {
			return [];
		}

		$recipient = is_string($data['Email'] ?? null) ?
			$data['Email'] :
			(is_string($data['Recipient'] ?? null) ? $data['Recipient'] : null);

		return [
			new DeliveryWebhookEvent(
				providerEventId: $recordType.':'.$eventIdPart,
				eventType: $eventType,
				providerMessageId: $messageId,
				recipientEmail: $recipient,
				occurredAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
				meta: array_filter([
					'recordType' => $recordType,
					'bounceType' => is_string($data['Type'] ?? null) ? $data['Type'] : null,
					'typeCode' => is_int($data['TypeCode'] ?? null) ? $data['TypeCode'] : null,
				], static fn (mixed $v): bool => null !== $v),
			),
		];
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\MailResend\Webhook;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Webhook\BatchDeliveryWebhookVerifierInterface;
use iikiti\Extension\Communications\Webhook\DeliveryWebhookEvent;
use iikiti\Extension\Communications\Webhook\WebhookVerificationException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies Resend webhooks signed with Svix headers (`svix-id`, `svix-timestamp`, `svix-signature`).
 */
final class ResendWebhookVerifier implements BatchDeliveryWebhookVerifierInterface
{
	private const int REPLAY_WINDOW_SECONDS = 300;

	public function supportsProvider(string $provider): bool
	{
		return EmailTransport::PROVIDER_RESEND === $provider;
	}

	public function verifyAndParse(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): DeliveryWebhookEvent {
		$events = $this->verifyAndParseBatch($request, $transport, $signingSecrets, $now);

		return $events[0] ?? throw new WebhookVerificationException('No actionable Resend webhook event in payload.');
	}

	public function verifyAndParseBatch(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): array {
		if ([] === $signingSecrets) {
			throw new WebhookVerificationException('No Resend webhook secrets configured.');
		}

		$svixId = $request->headers->get('svix-id') ?? '';
		$svixTs = $request->headers->get('svix-timestamp') ?? '';
		$svixSig = $request->headers->get('svix-signature') ?? '';
		if ('' === $svixId || '' === $svixTs || '' === $svixSig || !ctype_digit($svixTs)) {
			throw new WebhookVerificationException('Missing or invalid Svix webhook headers.');
		}

		$ts = (int) $svixTs;
		$current = $now ?? time();
		if (abs($current - $ts) > self::REPLAY_WINDOW_SECONDS) {
			throw new WebhookVerificationException('Resend webhook timestamp outside replay window.');
		}

		$rawBody = $request->getContent();
		$signedContent = $svixId.'.'.$svixTs.'.'.$rawBody;

		$signatures = [];
		foreach (explode(' ', $svixSig) as $part) {
			if (str_starts_with($part, 'v1,')) {
				$signatures[] = substr($part, 3);
			}
		}
		if ([] === $signatures) {
			throw new WebhookVerificationException('No v1 Svix signature present.');
		}

		$verified = false;
		foreach ($signingSecrets as $secret) {
			$rawSecret = str_starts_with($secret, 'whsec_') ? base64_decode(substr($secret, 6), true) : $secret;
			if (!is_string($rawSecret) || '' === $rawSecret) {
				continue;
			}
			$expected = base64_encode(hash_hmac('sha256', $signedContent, $rawSecret, true));
			foreach ($signatures as $candidate) {
				if (hash_equals($expected, $candidate)) {
					$verified = true;
					break 2;
				}
			}
		}

		if (!$verified) {
			throw new WebhookVerificationException('Invalid Resend Svix signature.');
		}

		try {
			$payload = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new WebhookVerificationException('Malformed JSON payload.', 0, $e);
		}

		if (!is_array($payload)) {
			throw new WebhookVerificationException('Invalid Resend payload.');
		}

		$type = is_string($payload['type'] ?? null) ? $payload['type'] : '';
		$eventType = match ($type) {
			'email.delivered' => DeliveryWebhookEvent::TYPE_DELIVERED,
			'email.bounced' => DeliveryWebhookEvent::TYPE_BOUNCE_HARD,
			'email.complained' => DeliveryWebhookEvent::TYPE_COMPLAINT,
			default => null,
		};
		if (null === $eventType) {
			return [];
		}

		$data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
		$providerMessageId = is_string($data['email_id'] ?? null) ? $data['email_id'] : null;
		$recipient = null;
		if (is_array($data['to'] ?? null) && is_string($data['to'][0] ?? null)) {
			$recipient = $data['to'][0];
		}

		return [
			new DeliveryWebhookEvent(
				providerEventId: $svixId,
				eventType: $eventType,
				providerMessageId: $providerMessageId,
				recipientEmail: $recipient,
				occurredAt: new \DateTimeImmutable('@'.$ts),
				meta: ['type' => $type],
			),
		];
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSquare\Webhook;

use iikiti\Extension\EcommercePayments\Contract\WebhookSignatureVerifierInterface;
use Symfony\Component\HttpFoundation\Request;

final readonly class SquareWebhookSignatureVerifier implements WebhookSignatureVerifierInterface
{
	private const REPLAY_TOLERANCE_SECONDS = 300;

	public function __construct(
		private ?string $canonicalNotificationUrl = null,
	) {
	}

	#[\Override]
	public function getGatewayCode(): string
	{
		return 'square';
	}

	#[\Override]
	public function verifyRequest(Request $request, #[\SensitiveParameter] array $signingSecrets, ?int $now = null): bool
	{
		$signature = $request->headers->get('x-square-hmacsha256-signature', '');
		if ('' === $signature || [] === $signingSecrets) {
			return false;
		}

		$rawBody = $request->getContent();
		$decoded = json_decode($rawBody, true);
		if (!is_array($decoded) || !isset($decoded['created_at']) || !is_string($decoded['created_at'])) {
			return false;
		}
		$createdTs = strtotime($decoded['created_at']);
		$nowTs = $now ?? time();
		if (false === $createdTs || abs($nowTs - $createdTs) > self::REPLAY_TOLERANCE_SECONDS) {
			return false;
		}

		$notificationUrl = $request->attributes->getString('_square_notification_url', $this->canonicalNotificationUrl ?? '');
		if ('' === $notificationUrl) {
			// Fail closed rather than trusting client-controlled Request::getUri().
			return false;
		}

		$payloadToSign = $notificationUrl.$rawBody;
		foreach ($signingSecrets as $secret) {
			if ('' === $secret) {
				continue;
			}
			$expected = base64_encode(hash_hmac('sha256', $payloadToSign, $secret, true));
			if (hash_equals($expected, $signature)) {
				return true;
			}
		}

		return false;
	}
}

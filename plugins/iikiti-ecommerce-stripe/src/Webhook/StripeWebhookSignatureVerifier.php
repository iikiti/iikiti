<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceStripe\Webhook;

use iikiti\Extension\EcommercePayments\Contract\WebhookSignatureVerifierInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies Stripe's `Stripe-Signature: t=<ts>,v1=<sig>[,v1=<sig2>]` header in constant time
 * with dual-secret rotation and a strict ±5 minute timestamp replay window.
 */
final readonly class StripeWebhookSignatureVerifier implements WebhookSignatureVerifierInterface
{
	public const DEFAULT_TOLERANCE_SECONDS = 300;

	#[\Override]
	public function getGatewayCode(): string
	{
		return 'stripe';
	}

	#[\Override]
	public function verifyRequest(Request $request, #[\SensitiveParameter] array $signingSecrets, ?int $now = null): bool
	{
		$header = $request->headers->get('Stripe-Signature', '');
		$rawBody = $request->getContent();

		return $this->verifyHeader($rawBody, $header, $signingSecrets, $now);
	}

	/**
	 * @param list<string> $signingSecrets
	 */
	public function verifyHeader(
		string $rawBody,
		string $signatureHeader,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
		int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
	): bool {
		if ('' === trim($signatureHeader) || $toleranceSeconds < 0) {
			return false;
		}

		$timestamp = null;
		$signatures = [];
		foreach (explode(',', $signatureHeader) as $part) {
			$kv = explode('=', trim($part), 2);
			if (2 !== count($kv)) {
				continue;
			}
			[$key, $val] = [trim($kv[0]), trim($kv[1])];
			if ('t' === $key && ctype_digit($val)) {
				$timestamp = (int) $val;
			} elseif ('v1' === $key && '' !== $val) {
				$signatures[] = strtolower($val);
			}
		}

		if (null === $timestamp || $timestamp <= 0 || [] === $signatures) {
			return false;
		}

		$current = $now ?? time();
		if (abs($current - $timestamp) > $toleranceSeconds) {
			return false;
		}

		$signedPayload = $timestamp.'.'.$rawBody;
		foreach ($signingSecrets as $secret) {
			if ('' === trim($secret)) {
				continue;
			}
			$expected = hash_hmac('sha256', $signedPayload, $secret);
			foreach ($signatures as $candidate) {
				if (hash_equals($expected, $candidate)) {
					return true;
				}
			}
		}

		return false;
	}
}

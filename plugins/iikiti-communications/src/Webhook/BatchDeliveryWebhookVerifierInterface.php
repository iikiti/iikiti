<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Webhook;

use iikiti\Extension\Communications\Entity\EmailTransport;
use Symfony\Component\HttpFoundation\Request;

/**
 * Optional extension for webhook providers (such as SendGrid Event Webhook)
 * that deliver multiple events in a single signed HTTP request batch.
 */
interface BatchDeliveryWebhookVerifierInterface extends DeliveryWebhookVerifierInterface
{
	/**
	 * @param list<string> $signingSecrets
	 *
	 * @return list<DeliveryWebhookEvent>
	 *
	 * @throws WebhookVerificationException
	 */
	public function verifyAndParseBatch(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): array;
}

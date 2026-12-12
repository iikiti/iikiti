<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Webhook;

use iikiti\Extension\Communications\Entity\EmailTransport;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

#[AutoconfigureTag('iikiti.communications.webhook_verifier')]
interface DeliveryWebhookVerifierInterface
{
	public function supportsProvider(string $provider): bool;

	/**
	 * @param list<string> $signingSecrets
	 *
	 * @throws WebhookVerificationException
	 */
	public function verifyAndParse(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): DeliveryWebhookEvent;
}

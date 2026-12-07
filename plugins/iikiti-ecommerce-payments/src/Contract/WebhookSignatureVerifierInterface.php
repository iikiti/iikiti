<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

#[AutoconfigureTag('iikiti.ecommerce.webhook_verifier')]
interface WebhookSignatureVerifierInterface
{
	public function getGatewayCode(): string;

	/**
	 * Verify raw-body signature & timestamp replay window before JSON decoding.
	 *
	 * @param list<string> $signingSecrets
	 */
	public function verifyRequest(Request $request, #[\SensitiveParameter] array $signingSecrets, ?int $now = null): bool;
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Contract;

/**
 * Result of initializing a non-cart direct payment session (e.g. for forms, donations, fees, deposits).
 */
final readonly class DirectPaymentSessionResult
{
	public const string MODE_CLIENT_SECRET = 'client_secret';
	public const string MODE_REDIRECT = 'redirect';
	public const string MODE_MANUAL = 'manual';

	public function __construct(
		public string $mode,
		public string $status,
		public ?string $gatewayReference = null,
		public ?string $clientSecret = null,
		public ?string $publishableKey = null,
		public ?string $redirectUrl = null,
		public ?string $message = null,
	) {
	}

	/**
	 * Safe client-facing payload (never includes secret keys or internal errors).
	 *
	 * @return array<string, mixed>
	 */
	public function toClientArray(): array
	{
		return array_filter([
			'mode' => $this->mode,
			'status' => $this->status,
			'clientSecret' => $this->clientSecret,
			'publishableKey' => $this->publishableKey,
			'redirectUrl' => $this->redirectUrl,
			'message' => $this->message,
		], static fn (mixed $v): bool => null !== $v);
	}
}

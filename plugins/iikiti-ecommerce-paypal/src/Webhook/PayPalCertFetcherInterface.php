<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayPal\Webhook;

interface PayPalCertFetcherInterface
{
	/**
	 * Fetches and returns the PEM-encoded X.509 certificate from an already-allowlisted PayPal cert URL.
	 * Returns null on transport failure or invalid response.
	 */
	public function fetchPem(string $certUrl): ?string;
}

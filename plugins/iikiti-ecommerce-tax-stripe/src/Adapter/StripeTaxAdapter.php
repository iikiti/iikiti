<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxStripe\Adapter;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxAdapterInterface;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxCommitRequest;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxQuote;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxRequest;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxTransactionResult;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxVoidRequest;
use iikiti\Extension\EcommerceTaxProviders\Contract\TaxProviderCredentials;
use iikiti\Extension\EcommerceTaxProviders\Entity\TaxProviderConfig;
use iikiti\Extension\EcommerceTaxStripe\EcommerceTaxStripeBundle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class StripeTaxAdapter implements LiveTaxAdapterInterface
{
	private const API_BASE = 'https://api.stripe.com/v1';

	public function __construct(
		private HttpClientInterface $httpClient,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceTaxStripeBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getProviderCode(): string
	{
		return 'stripe_tax';
	}

	#[\Override]
	public function getDisplayName(): string
	{
		return 'Stripe Tax';
	}

	#[\Override]
	public function calculate(LiveTaxRequest $request, TaxProviderCredentials $credentials): LiveTaxQuote
	{
		$secretKey = $credentials->getString('secret_key');
		if (null === $secretKey) {
			throw new \RuntimeException('Stripe Tax secret_key is not configured.');
		}

		$payload = [
			'currency' => strtolower($request->currencyCode),
			'customer_details' => [
				'address' => array_filter([
					'line1' => $request->destination['line1'] ?? null,
					'city' => $request->destination['city'] ?? null,
					'state' => $request->destination['state'] ?? null,
					'postal_code' => $request->destination['postalCode'] ?? null,
					'country' => strtoupper($request->destination['country']),
				], static fn ($v): bool => null !== $v && '' !== $v),
				'address_source' => 'shipping',
			],
			'line_items' => array_map(static function ($item) use ($request): array {
				$entry = [
					'amount' => max(0, $item->amountMinor),
					'quantity' => max(1, $item->quantity),
					'reference' => $item->reference,
					'tax_behavior' => $request->taxInclusive ? 'inclusive' : 'exclusive',
				];
				if ('standard' !== $item->taxClassCode && '' !== trim($item->taxClassCode)) {
					$entry['tax_code'] = trim($item->taxClassCode);
				}

				return $entry;
			}, $request->lineItems),
		];
		if ($request->shippingMinor > 0) {
			$payload['shipping_cost'] = [
				'amount' => $request->shippingMinor,
				'tax_behavior' => $request->taxInclusive ? 'inclusive' : 'exclusive',
			];
		}

		$data = $this->post('/tax/calculations', $secretKey, $payload);
		$totalTaxMinor = (int) ($data['tax_amount_exclusive'] ?? 0) + ($request->taxInclusive ? (int) ($data['tax_amount_inclusive'] ?? 0) : 0);
		$lines = [];
		if (is_array($data['tax_breakdown'] ?? null)) {
			foreach ($data['tax_breakdown'] as $breakdown) {
				if (!is_array($breakdown)) {
					continue;
				}
				$details = is_array($breakdown['tax_rate_details'] ?? null) ? $breakdown['tax_rate_details'] : [];
				$lines[] = [
					'label' => is_string($details['tax_type'] ?? null) ? strtoupper($details['tax_type']) : 'Stripe Tax',
					'rate' => isset($details['percentage_decimal']) ? (string) $details['percentage_decimal'].'%' : '0%',
					'amount' => Money::ofMinor(max(0, (int) ($breakdown['amount'] ?? 0)), $request->currencyCode),
				];
			}
		}

		return new LiveTaxQuote(
			totalTax: Money::ofMinor(max(0, $totalTaxMinor), $request->currencyCode),
			lines: $lines,
			calculationRef: is_string($data['id'] ?? null) ? $data['id'] : null,
		);
	}

	#[\Override]
	public function commit(LiveTaxCommitRequest $request, TaxProviderCredentials $credentials): LiveTaxTransactionResult
	{
		$secretKey = $credentials->getString('secret_key');
		if (null === $secretKey) {
			return new LiveTaxTransactionResult(false, errorMessage: 'Stripe Tax secret_key is not configured.');
		}
		if (null === $request->calculationRef || '' === trim($request->calculationRef)) {
			return new LiveTaxTransactionResult(false, errorMessage: 'Stripe Tax calculation reference is missing.');
		}

		try {
			$data = $this->post(
				'/tax/transactions/create_from_calculation',
				$secretKey,
				[
					'calculation' => $request->calculationRef,
					'reference' => $request->orderNumber,
				],
				['Idempotency-Key' => sprintf('iikiti-tax-commit-%d-%d', $request->siteId, $request->orderId)],
			);

			return new LiveTaxTransactionResult(
				success: is_string($data['id'] ?? null) && '' !== $data['id'],
				externalTransactionId: is_string($data['id'] ?? null) ? $data['id'] : null,
			);
		} catch (\Throwable $e) {
			return new LiveTaxTransactionResult(false, errorMessage: $e->getMessage());
		}
	}

	#[\Override]
	public function voidOrRefund(LiveTaxVoidRequest $request, TaxProviderCredentials $credentials): bool
	{
		$secretKey = $credentials->getString('secret_key');
		if (null === $secretKey) {
			return false;
		}
		$payload = [
			'mode' => null !== $request->refundAmountMinor ? 'partial' : 'full',
			'original_transaction' => $request->externalTransactionId,
			'reference' => sprintf('%s-%s-%s', $request->orderNumber, $request->reason, null !== $request->refundAmountMinor ? (string) $request->refundAmountMinor : 'full'),
		];
		if (null !== $request->refundAmountMinor) {
			$payload['flat_amount'] = -abs($request->refundAmountMinor);
		}

		$idempotencyKey = sprintf(
			'iikiti-tax-void-%d-%d-%s-%s',
			$request->siteId,
			$request->orderId,
			$request->reason,
			null !== $request->refundAmountMinor ? (string) $request->refundAmountMinor : 'full',
		);

		try {
			$data = $this->post('/tax/transactions/create_reversal', $secretKey, $payload, ['Idempotency-Key' => $idempotencyKey]);

			return is_string($data['id'] ?? null) && '' !== $data['id'];
		} catch (\Throwable) {
			return false;
		}
	}

	#[\Override]
	public function testConnection(TaxProviderConfig $config, TaxProviderCredentials $credentials): array
	{
		if (!$credentials->has('secret_key')) {
			return ['ok' => false, 'message' => 'Stripe Tax secret_key is missing.'];
		}

		try {
			$url = self::API_BASE.'/tax/settings';
			if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
				throw new \RuntimeException('Unsafe Stripe Tax URL.');
			}
			$response = $this->httpClient->request('GET', $url, [
				'headers' => ['Authorization' => 'Bearer '.$credentials->getString('secret_key')],
				'max_redirects' => 0,
				'timeout' => 4.0,
			]);
			$status = $response->getStatusCode();

			return $status >= 200 && $status < 300 ?
				['ok' => true, 'message' => 'Connected to Stripe Tax successfully.'] :
				['ok' => false, 'message' => sprintf('Stripe Tax returned HTTP %d.', $status)];
		} catch (\Throwable $e) {
			return ['ok' => false, 'message' => 'Unable to reach Stripe Tax API.'];
		}
	}

	/**
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $extraHeaders
	 *
	 * @return array<string, mixed>
	 */
	private function post(string $path, string $secretKey, array $body, array $extraHeaders = []): array
	{
		$url = self::API_BASE.$path;
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
			throw new \RuntimeException('Unsafe Stripe Tax URL.');
		}
		$headers = array_merge([
			'Authorization' => 'Bearer '.$secretKey,
			'Accept' => 'application/json',
		], $extraHeaders);

		$response = $this->httpClient->request('POST', $url, [
			'headers' => $headers,
			'body' => http_build_query($body),
			'max_redirects' => 0,
			'timeout' => 4.0,
		]);
		$status = $response->getStatusCode();
		$data = $response->toArray(false);
		if ($status >= 400) {
			$msg = is_array($data['error'] ?? null) && is_string($data['error']['message'] ?? null) ? $data['error']['message'] : 'HTTP '.$status;
			throw new \RuntimeException('Stripe Tax error: '.$msg);
		}

		return $data;
	}
}

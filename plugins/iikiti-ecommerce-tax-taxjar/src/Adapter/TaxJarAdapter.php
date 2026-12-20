<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxTaxJar\Adapter;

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
use iikiti\Extension\EcommerceTaxTaxJar\EcommerceTaxTaxJarBundle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class TaxJarAdapter implements LiveTaxAdapterInterface
{
	private const PROD_BASE = 'https://api.taxjar.com/v2';
	private const SANDBOX_BASE = 'https://api.sandbox.taxjar.com/v2';

	public function __construct(
		private HttpClientInterface $httpClient,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceTaxTaxJarBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getProviderCode(): string
	{
		return 'taxjar';
	}

	#[\Override]
	public function getDisplayName(): string
	{
		return 'TaxJar';
	}

	#[\Override]
	public function calculate(LiveTaxRequest $request, TaxProviderCredentials $credentials): LiveTaxQuote
	{
		$token = $this->requireToken($credentials);
		$currency = $request->currencyCode;
		$payload = [
			'from_country' => is_string($request->originAddress['country'] ?? null) ? strtoupper($request->originAddress['country']) : 'US',
			'from_zip' => is_string($request->originAddress['postalCode'] ?? null) ? $request->originAddress['postalCode'] : null,
			'from_state' => is_string($request->originAddress['state'] ?? null) ? $request->originAddress['state'] : null,
			'to_country' => strtoupper($request->destination['country']),
			'to_zip' => $request->destination['postalCode'] ?? null,
			'to_state' => $request->destination['state'] ?? null,
			'to_city' => $request->destination['city'] ?? null,
			'to_street' => $request->destination['line1'] ?? null,
			'shipping' => Money::ofMinor($request->shippingMinor, $currency)->toMajorFloat(),
			'line_items' => array_map(static function ($item) use ($currency): array {
				$qty = max(1, $item->quantity);
				$line = [
					'id' => $item->reference,
					'quantity' => $qty,
					'unit_price' => Money::ofMinor(intdiv($item->amountMinor, $qty), $currency)->toMajorFloat(),
				];
				if ('standard' !== $item->taxClassCode && '' !== trim($item->taxClassCode)) {
					$line['product_tax_code'] = trim($item->taxClassCode);
				}

				return $line;
			}, $request->lineItems),
		];
		if ($request->discountMinor > 0 && [] !== $payload['line_items']) {
			$payload['line_items'][0]['discount'] = Money::ofMinor($request->discountMinor, $currency)->toMajorFloat();
		}

		$data = $this->request($credentials, 'POST', '/taxes', $token, $payload);
		$tax = is_array($data['tax'] ?? null) ? $data['tax'] : [];
		$totalTax = Money::fromMajorFloat(max(0.0, (float) ($tax['amount_to_collect'] ?? 0)), $currency);
		$ratePct = isset($tax['rate']) ? sprintf('%.4f%%', ((float) $tax['rate']) * 100) : '0%';

		return new LiveTaxQuote(
			totalTax: $totalTax,
			lines: [
				[
					'label' => 'TaxJar',
					'rate' => $ratePct,
					'amount' => $totalTax,
				],
			],
			calculationRef: null,
		);
	}

	#[\Override]
	public function commit(LiveTaxCommitRequest $request, TaxProviderCredentials $credentials): LiveTaxTransactionResult
	{
		try {
			$token = $this->requireToken($credentials);
			$currency = $request->currencyCode;
			$data = $this->request($credentials, 'POST', '/transactions/orders', $token, [
				'transaction_id' => $request->orderNumber,
				'transaction_date' => new \DateTimeImmutable()->format('Y-m-d'),
				'from_country' => is_string($request->originAddress['country'] ?? null) ? strtoupper($request->originAddress['country']) : 'US',
				'from_zip' => is_string($request->originAddress['postalCode'] ?? null) ? $request->originAddress['postalCode'] : null,
				'from_state' => is_string($request->originAddress['state'] ?? null) ? $request->originAddress['state'] : null,
				'to_country' => is_string($request->destination['country'] ?? null) ? strtoupper($request->destination['country']) : 'US',
				'to_zip' => is_string($request->destination['postalCode'] ?? null) ? $request->destination['postalCode'] : null,
				'to_state' => is_string($request->destination['state'] ?? null) ? $request->destination['state'] : null,
				'amount' => Money::ofMinor(max(0, $request->subtotalMinor - $request->discountMinor), $currency)->toMajorFloat(),
				'shipping' => Money::ofMinor($request->shippingMinor, $currency)->toMajorFloat(),
				'sales_tax' => Money::ofMinor($request->totalTaxMinor, $currency)->toMajorFloat(),
				'line_items' => array_map(static function ($item) use ($currency): array {
					$qty = max(1, $item->quantity);

					return [
						'id' => $item->reference,
						'quantity' => $qty,
						'unit_price' => Money::ofMinor(intdiv($item->amountMinor, $qty), $currency)->toMajorFloat(),
					];
				}, $request->lineItems),
			]);
			$order = is_array($data['order'] ?? null) ? $data['order'] : [];
			$txId = is_string($order['transaction_id'] ?? null) ? $order['transaction_id'] : $request->orderNumber;

			return new LiveTaxTransactionResult(true, externalTransactionId: $txId);
		} catch (\Throwable $e) {
			return new LiveTaxTransactionResult(false, errorMessage: $e->getMessage());
		}
	}

	#[\Override]
	public function voidOrRefund(LiveTaxVoidRequest $request, TaxProviderCredentials $credentials): bool
	{
		try {
			$token = $this->requireToken($credentials);
			if (null !== $request->refundAmountMinor) {
				$refundMajor = Money::ofMinor(abs($request->refundAmountMinor), $request->currencyCode)->toMajorFloat();
				$this->request($credentials, 'POST', '/transactions/refunds', $token, [
					'transaction_id' => $request->externalTransactionId.'-refund-'.abs($request->refundAmountMinor),
					'transaction_reference_id' => $request->externalTransactionId,
					'transaction_date' => new \DateTimeImmutable()->format('Y-m-d'),
					'amount' => $refundMajor,
					'shipping' => 0,
					'sales_tax' => 0,
				]);
			} else {
				$this->request($credentials, 'DELETE', '/transactions/orders/'.rawurlencode($request->externalTransactionId), $token);
			}

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	#[\Override]
	public function testConnection(TaxProviderConfig $config, TaxProviderCredentials $credentials): array
	{
		if (!$credentials->has('api_token')) {
			return ['ok' => false, 'message' => 'TaxJar api_token is missing.'];
		}

		try {
			$this->request($credentials, 'GET', '/categories', $this->requireToken($credentials));

			return ['ok' => true, 'message' => 'Connected to TaxJar successfully.'];
		} catch (\Throwable) {
			return ['ok' => false, 'message' => 'Unable to reach TaxJar API.'];
		}
	}

	private function baseUrl(TaxProviderCredentials $credentials): string
	{
		return $credentials->isProduction() ? self::PROD_BASE : self::SANDBOX_BASE;
	}

	private function requireToken(TaxProviderCredentials $credentials): string
	{
		$token = $credentials->getString('api_token');
		if (null === $token) {
			throw new \RuntimeException('TaxJar api_token is not configured.');
		}

		return $token;
	}

	/**
	 * @param array<string, mixed>|null $body
	 *
	 * @return array<string, mixed>
	 */
	private function request(TaxProviderCredentials $credentials, string $method, string $path, string $token, ?array $body = null): array
	{
		$url = $this->baseUrl($credentials).$path;
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
			throw new \RuntimeException('Unsafe TaxJar URL.');
		}
		$options = [
			'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
			'max_redirects' => 0,
			'timeout' => 4.0,
		];
		if (null !== $body) {
			$options['json'] = $body;
		}
		$response = $this->httpClient->request($method, $url, $options);
		$status = $response->getStatusCode();
		$data = $response->toArray(false);
		if ($status >= 400) {
			$msg = is_string($data['detail'] ?? null) ? $data['detail'] : 'HTTP '.$status;
			throw new \RuntimeException('TaxJar error: '.$msg);
		}

		return $data;
	}
}

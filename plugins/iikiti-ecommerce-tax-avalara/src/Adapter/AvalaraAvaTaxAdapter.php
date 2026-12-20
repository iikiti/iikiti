<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxAvalara\Adapter;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceTaxAvalara\EcommerceTaxAvalaraBundle;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxAdapterInterface;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxCommitRequest;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxQuote;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxRequest;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxTransactionResult;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxVoidRequest;
use iikiti\Extension\EcommerceTaxProviders\Contract\TaxProviderCredentials;
use iikiti\Extension\EcommerceTaxProviders\Entity\TaxProviderConfig;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class AvalaraAvaTaxAdapter implements LiveTaxAdapterInterface
{
	private const PROD_BASE = 'https://rest.avatax.com/api/v2';
	private const SANDBOX_BASE = 'https://sandbox-rest.avatax.com/api/v2';

	public function __construct(
		private HttpClientInterface $httpClient,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceTaxAvalaraBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getProviderCode(): string
	{
		return 'avalara_avatax';
	}

	#[\Override]
	public function getDisplayName(): string
	{
		return 'Avalara AvaTax';
	}

	#[\Override]
	public function calculate(LiveTaxRequest $request, TaxProviderCredentials $credentials): LiveTaxQuote
	{
		$authHeader = $this->buildAuthHeader($credentials);
		$companyCode = is_string($request->providerOptions['companyCode'] ?? null) ? $request->providerOptions['companyCode'] : 'DEFAULT';
		$currency = $request->currencyCode;
		$lines = [];
		foreach ($request->lineItems as $idx => $item) {
			$line = [
				'number' => (string) ($idx + 1),
				'quantity' => max(1, $item->quantity),
				'amount' => Money::ofMinor($item->amountMinor, $currency)->toMajorFloat(),
				'itemCode' => $item->reference,
				'taxIncluded' => $request->taxInclusive,
			];
			if ('standard' !== $item->taxClassCode && '' !== trim($item->taxClassCode)) {
				$line['taxCode'] = trim($item->taxClassCode);
			}
			$lines[] = $line;
		}
		if ($request->shippingMinor > 0) {
			$lines[] = [
				'number' => 'shipping',
				'quantity' => 1,
				'amount' => Money::ofMinor($request->shippingMinor, $currency)->toMajorFloat(),
				'itemCode' => 'SHIPPING',
				'taxCode' => 'FR020100',
				'taxIncluded' => $request->taxInclusive,
			];
		}

		$addresses = [
			'shipTo' => array_filter([
				'line1' => $request->destination['line1'] ?? null,
				'city' => $request->destination['city'] ?? null,
				'region' => $request->destination['state'] ?? null,
				'postalCode' => $request->destination['postalCode'] ?? null,
				'country' => strtoupper($request->destination['country']),
			], static fn ($v): bool => null !== $v && '' !== $v),
		];
		if ([] !== $request->originAddress && is_string($request->originAddress['country'] ?? null)) {
			$addresses['shipFrom'] = array_filter([
				'line1' => $request->originAddress['line1'] ?? null,
				'city' => $request->originAddress['city'] ?? null,
				'region' => $request->originAddress['state'] ?? null,
				'postalCode' => $request->originAddress['postalCode'] ?? null,
				'country' => strtoupper($request->originAddress['country']),
			], static fn ($v): bool => is_string($v) && '' !== $v);
		}

		$payload = [
			'type' => 'SalesOrder',
			'commit' => false,
			'companyCode' => $companyCode,
			'date' => new \DateTimeImmutable()->format('Y-m-d'),
			'customerCode' => $request->customerReference ?? 'guest',
			'currencyCode' => $currency,
			'addresses' => $addresses,
			'lines' => $lines,
		];
		if ($request->discountMinor > 0) {
			$payload['discount'] = Money::ofMinor($request->discountMinor, $currency)->toMajorFloat();
		}

		$data = $this->post($credentials, '/transactions/create', $authHeader, $payload);
		$totalTax = Money::fromMajorFloat(max(0.0, (float) ($data['totalTax'] ?? 0)), $currency);
		$taxLines = [];
		if (is_array($data['summary'] ?? null)) {
			foreach ($data['summary'] as $summary) {
				if (!is_array($summary)) {
					continue;
				}
				$ratePct = isset($summary['rate']) ? sprintf('%.4f%%', ((float) $summary['rate']) * 100) : '0%';
				$taxLines[] = [
					'label' => is_string($summary['taxName'] ?? null) ? $summary['taxName'] : 'AvaTax',
					'rate' => $ratePct,
					'amount' => Money::fromMajorFloat(max(0.0, (float) ($summary['tax'] ?? 0)), $currency),
				];
			}
		}

		return new LiveTaxQuote(
			totalTax: $totalTax,
			lines: $taxLines,
			calculationRef: is_string($data['code'] ?? null) ? $data['code'] : null,
		);
	}

	#[\Override]
	public function commit(LiveTaxCommitRequest $request, TaxProviderCredentials $credentials): LiveTaxTransactionResult
	{
		try {
			$authHeader = $this->buildAuthHeader($credentials);
			$companyCode = is_string($request->providerOptions['companyCode'] ?? null) ? $request->providerOptions['companyCode'] : 'DEFAULT';
			$currency = $request->currencyCode;
			$lines = [];
			foreach ($request->lineItems as $idx => $item) {
				$lines[] = [
					'number' => (string) ($idx + 1),
					'quantity' => max(1, $item->quantity),
					'amount' => Money::ofMinor($item->amountMinor, $currency)->toMajorFloat(),
					'itemCode' => $item->reference,
				];
			}
			if ($request->shippingMinor > 0) {
				$lines[] = [
					'number' => 'shipping',
					'quantity' => 1,
					'amount' => Money::ofMinor($request->shippingMinor, $currency)->toMajorFloat(),
					'itemCode' => 'SHIPPING',
					'taxCode' => 'FR020100',
				];
			}
			if ([] === $lines) {
				$lines[] = [
					'number' => '1',
					'quantity' => 1,
					'amount' => Money::ofMinor($request->subtotalMinor, $currency)->toMajorFloat(),
				];
			}
			$shipTo = array_filter([
				'line1' => is_string($request->destination['line1'] ?? null) ? $request->destination['line1'] : null,
				'city' => is_string($request->destination['city'] ?? null) ? $request->destination['city'] : null,
				'region' => is_string($request->destination['state'] ?? null) ? $request->destination['state'] : null,
				'postalCode' => is_string($request->destination['postalCode'] ?? null) ? $request->destination['postalCode'] : null,
				'country' => is_string($request->destination['country'] ?? null) ? strtoupper($request->destination['country']) : null,
			], static fn (?string $v): bool => null !== $v && '' !== $v);

			$payload = [
				'type' => 'SalesInvoice',
				'commit' => true,
				'code' => $request->orderNumber,
				'companyCode' => $companyCode,
				'date' => new \DateTimeImmutable()->format('Y-m-d'),
				'customerCode' => 'order-'.$request->orderId,
				'currencyCode' => $currency,
				'addresses' => ['shipTo' => $shipTo],
				'lines' => $lines,
			];
			if ($request->discountMinor > 0) {
				$payload['discount'] = Money::ofMinor($request->discountMinor, $currency)->toMajorFloat();
			}
			$data = $this->post($credentials, '/transactions/create', $authHeader, $payload);

			return new LiveTaxTransactionResult(
				success: is_string($data['code'] ?? null) && '' !== $data['code'],
				externalTransactionId: is_string($data['code'] ?? null) ? $data['code'] : null,
			);
		} catch (\Throwable $e) {
			return new LiveTaxTransactionResult(false, errorMessage: $e->getMessage());
		}
	}

	#[\Override]
	public function voidOrRefund(LiveTaxVoidRequest $request, TaxProviderCredentials $credentials): bool
	{
		try {
			$authHeader = $this->buildAuthHeader($credentials);
			$companyCode = is_string($request->providerOptions['companyCode'] ?? null) ? $request->providerOptions['companyCode'] : 'DEFAULT';
			if (null !== $request->refundAmountMinor) {
				$refundMajor = Money::ofMinor(abs($request->refundAmountMinor), $request->currencyCode)->toMajorFloat();
				$this->post($credentials, '/transactions/create', $authHeader, [
					'type' => 'ReturnInvoice',
					'commit' => true,
					'code' => $request->orderNumber.'-refund-'.$request->refundAmountMinor,
					'companyCode' => $companyCode,
					'date' => new \DateTimeImmutable()->format('Y-m-d'),
					'customerCode' => 'order-'.$request->orderId,
					'currencyCode' => $request->currencyCode,
					'lines' => [
						['number' => '1', 'quantity' => 1, 'amount' => -$refundMajor],
					],
				]);

				return true;
			}
			$path = sprintf('/companies/%s/transactions/%s/void', rawurlencode($companyCode), rawurlencode($request->externalTransactionId));
			$this->post($credentials, $path, $authHeader, ['code' => 'DocVoided']);

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	#[\Override]
	public function testConnection(TaxProviderConfig $config, TaxProviderCredentials $credentials): array
	{
		if (!$credentials->has('account_id') || !$credentials->has('license_key')) {
			return ['ok' => false, 'message' => 'Avalara account_id and license_key are required.'];
		}

		try {
			$url = $this->baseUrl($credentials).'/utilities/ping';
			if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
				throw new \RuntimeException('Unsafe Avalara URL.');
			}
			$response = $this->httpClient->request('GET', $url, [
				'headers' => ['Authorization' => $this->buildAuthHeader($credentials), 'Accept' => 'application/json'],
				'max_redirects' => 0,
				'timeout' => 4.0,
			]);
			$data = $response->toArray(false);

			return true === ($data['authenticated'] ?? false) ?
				['ok' => true, 'message' => 'Authenticated with Avalara AvaTax.'] :
				['ok' => false, 'message' => 'Avalara authentication failed.'];
		} catch (\Throwable) {
			return ['ok' => false, 'message' => 'Unable to reach Avalara AvaTax API.'];
		}
	}

	private function baseUrl(TaxProviderCredentials $credentials): string
	{
		return $credentials->isProduction() ? self::PROD_BASE : self::SANDBOX_BASE;
	}

	private function buildAuthHeader(TaxProviderCredentials $credentials): string
	{
		$accountId = $credentials->getString('account_id');
		$licenseKey = $credentials->getString('license_key');
		if (null === $accountId || null === $licenseKey) {
			throw new \RuntimeException('Avalara account_id and license_key are required.');
		}

		return 'Basic '.base64_encode($accountId.':'.$licenseKey);
	}

	/**
	 * @param array<string, mixed> $body
	 *
	 * @return array<string, mixed>
	 */
	private function post(TaxProviderCredentials $credentials, string $path, string $authHeader, array $body): array
	{
		$url = $this->baseUrl($credentials).$path;
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
			throw new \RuntimeException('Unsafe Avalara URL.');
		}
		$response = $this->httpClient->request('POST', $url, [
			'headers' => ['Authorization' => $authHeader, 'Accept' => 'application/json'],
			'json' => $body,
			'max_redirects' => 0,
			'timeout' => 4.0,
		]);
		$status = $response->getStatusCode();
		$data = $response->toArray(false);
		if ($status >= 400) {
			$msg = is_array($data['error'] ?? null) && is_string($data['error']['message'] ?? null) ? $data['error']['message'] : 'HTTP '.$status;
			throw new \RuntimeException('Avalara error: '.$msg);
		}

		return $data;
	}
}

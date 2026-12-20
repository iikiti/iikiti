<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingDhl\Adapter;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceShipping\Contract\CarrierApiCalculatorInterface;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierCapabilities;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierCredentials;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierLabelRequest;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierLabelResult;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierRateQuote;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierRateRequest;
use iikiti\Extension\EcommerceShippingCarriers\Contract\NormalizedTrackingBatch;
use iikiti\Extension\EcommerceShippingCarriers\Contract\NormalizedTrackingEvent;
use iikiti\Extension\EcommerceShippingCarriers\Contract\NormalizedTrackingUpdate;
use iikiti\Extension\EcommerceShippingCarriers\Contract\ShippingCarrierAdapterInterface;
use iikiti\Extension\EcommerceShippingCarriers\Service\LiveCarrierRateService;
use iikiti\Extension\EcommerceShippingDhl\EcommerceShippingDhlBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class DhlAdapter implements ShippingCarrierAdapterInterface, CarrierApiCalculatorInterface
{
	private const PROD_BASE = 'https://express.api.dhl.com/mydhlapi';
	private const SANDBOX_BASE = 'https://express.api.dhl.com/mydhlapi/test';

	public function __construct(
		private HttpClientInterface $httpClient,
		private ?LiveCarrierRateService $rateService = null,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingDhlBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getCarrierCode(): string
	{
		return 'dhl';
	}

	#[\Override]
	public function getDisplayName(): string
	{
		return 'DHL Express';
	}

	#[\Override]
	public function getCapabilities(): CarrierCapabilities
	{
		return new CarrierCapabilities(true, true, false, true, true, ['pdf', 'zpl']);
	}

	#[\Override]
	public function getAllowedLabelHosts(): array
	{
		return [];
	}

	#[\Override]
	public function quote(int $siteId, array $destination, int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): array
	{
		return $this->rateService?->quoteWithAdapter($this, $siteId, $destination, $totalWeightGrams, $itemCount, $currencyCode, $configuration) ?? [];
	}

	#[\Override]
	public function quoteRates(CarrierRateRequest $request, CarrierCredentials $credentials): array
	{
		$data = $this->request($credentials, 'POST', '/rates', [
			'customerDetails' => [
				'shipperDetails' => ['postalCode' => $request->origin->postalCode ?? '', 'cityName' => $request->origin->city ?? '', 'countryCode' => $request->origin->country],
				'receiverDetails' => ['postalCode' => $request->destination->postalCode ?? '', 'cityName' => $request->destination->city ?? '', 'countryCode' => $request->destination->country],
			],
			'plannedShippingDateAndTime' => new \DateTimeImmutable('+1 day')->format('Y-m-d\TH:i:s \G\M\T+00:00'),
			'unitOfMeasurement' => 'metric',
			'packages' => [
				[
					'weight' => round($request->parcel->weightGrams / 1000, 3),
					'dimensions' => [
						'length' => (int) ceil($request->parcel->lengthMm / 10),
						'width' => (int) ceil($request->parcel->widthMm / 10),
						'height' => (int) ceil($request->parcel->heightMm / 10),
					],
				],
			],
		]);

		$quotes = [];
		foreach ($data['products'] ?? [] as $product) {
			if (!is_array($product)) {
				continue;
			}
			$code = is_string($product['productCode'] ?? null) ? $product['productCode'] : 'P';
			$name = is_string($product['productName'] ?? null) ? $product['productName'] : 'DHL Express';
			$total = $product['totalPrice'][0] ?? [];
			$amount = (float) ($total['price'] ?? 0);
			$currency = is_string($total['priceCurrency'] ?? null) ? strtoupper($total['priceCurrency']) : $request->currencyCode;
			if ($amount <= 0) {
				continue;
			}
			$quotes[] = new CarrierRateQuote(
				serviceCode: strtolower('dhl_'.$code),
				label: $name,
				amount: Money::fromMajorFloat($amount, $currency),
			);
		}

		return $quotes;
	}

	#[\Override]
	public function purchaseLabel(CarrierLabelRequest $request, CarrierCredentials $credentials): CarrierLabelResult
	{
		try {
			$data = $this->request($credentials, 'POST', '/shipments', [
				'plannedShippingDateAndTime' => new \DateTimeImmutable('+1 day')->format('Y-m-d\TH:i:s \G\M\T+00:00'),
				'productCode' => strtoupper((string) preg_replace('/^dhl_/', '', $request->serviceCode)),
				'accounts' => [['typeCode' => 'shipper', 'number' => $credentials->getString('account_number', '')]],
				'customerDetails' => [
					'shipperDetails' => [
						'postalAddress' => [
							'postalCode' => $request->origin->postalCode ?? '',
							'cityName' => $request->origin->city ?? '',
							'countryCode' => $request->origin->country,
							'addressLine1' => $request->origin->line1 ?? '',
						],
						'contactInformation' => ['fullName' => $request->origin->name ?? 'Shipper', 'phone' => $request->origin->phone ?? '0000000000'],
					],
					'receiverDetails' => [
						'postalAddress' => [
							'postalCode' => $request->destination->postalCode ?? '',
							'cityName' => $request->destination->city ?? '',
							'countryCode' => $request->destination->country,
							'addressLine1' => $request->destination->line1 ?? '',
						],
						'contactInformation' => ['fullName' => $request->destination->name ?? 'Recipient', 'phone' => $request->destination->phone ?? '0000000000'],
					],
				],
				'content' => [
					'packages' => [
						[
							'weight' => round($request->parcel->weightGrams / 1000, 3),
							'dimensions' => [
								'length' => (int) ceil($request->parcel->lengthMm / 10),
								'width' => (int) ceil($request->parcel->widthMm / 10),
								'height' => (int) ceil($request->parcel->heightMm / 10),
							],
						],
					],
					'isCustomsDeclarable' => false,
					'description' => 'Order #'.$request->orderId,
					'unitOfMeasurement' => 'metric',
				],
				'outputImageProperties' => ['encodingFormat' => strtolower($request->labelFormat)],
			]);
			$doc = $data['documents'][0] ?? [];
			$b64 = is_string($doc['content'] ?? null) ? $doc['content'] : '';
			$bytes = '' !== $b64 ? base64_decode($b64, true) : false;

			return new CarrierLabelResult(
				success: false !== $bytes && '' !== $bytes,
				externalShipmentId: is_string($data['shipmentTrackingNumber'] ?? null) ? $data['shipmentTrackingNumber'] : null,
				trackingNumber: is_string($data['shipmentTrackingNumber'] ?? null) ? $data['shipmentTrackingNumber'] : null,
				labelFormat: strtolower($request->labelFormat),
				labelBytes: false !== $bytes ? $bytes : null,
			);
		} catch (\Throwable $e) {
			return new CarrierLabelResult(false, errorMessage: $e->getMessage());
		}
	}

	#[\Override]
	public function voidLabel(int $siteId, string $externalShipmentId, CarrierCredentials $credentials): bool
	{
		return false;
	}

	#[\Override]
	public function fetchTracking(int $siteId, string $trackingNumber, CarrierCredentials $credentials): ?NormalizedTrackingUpdate
	{
		try {
			$data = $this->request($credentials, 'GET', '/shipments/'.rawurlencode($trackingNumber).'/tracking');
			$raw = strtoupper((string) ($data['shipments'][0]['status'] ?? 'TRANSIT'));
			$status = str_contains($raw, 'DELIVERED') ? 'delivered' : 'in_transit';

			return new NormalizedTrackingUpdate($trackingNumber, $status, []);
		} catch (\Throwable) {
			return null;
		}
	}

	#[\Override]
	public function verifyWebhookRequest(Request $request, array $signingSecrets): bool
	{
		$provided = $request->headers->get('X-DHL-Signature', '');
		if ('' === $provided) {
			return false;
		}
		$payload = $request->getContent();
		foreach ($signingSecrets as $secret) {
			if (hash_equals(hash_hmac('sha256', $payload, $secret), $provided)) {
				return true;
			}
		}

		return false;
	}

	#[\Override]
	public function normalizeWebhook(Request $request): ?NormalizedTrackingBatch
	{
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['trackingNumber'] ?? null)) {
			return null;
		}
		$raw = strtoupper((string) ($data['status'] ?? 'TRANSIT'));
		$status = str_contains($raw, 'DELIVERED') ? 'delivered' : 'in_transit';
		$eventId = is_string($data['eventId'] ?? null) ? $data['eventId'] : hash('sha256', $request->getContent());

		return new NormalizedTrackingBatch([
			new NormalizedTrackingEvent($eventId, $data['trackingNumber'], $status, new \DateTimeImmutable(), $raw),
		]);
	}

	private function baseUrl(CarrierCredentials $credentials): string
	{
		return $credentials->isProduction() ? self::PROD_BASE : self::SANDBOX_BASE;
	}

	/**
	 * @param array<string, mixed>|null $json
	 *
	 * @return array<string, mixed>
	 */
	private function request(CarrierCredentials $credentials, string $method, string $path, ?array $json = null): array
	{
		$apiKey = $credentials->getString('api_key');
		$apiSecret = $credentials->getString('api_secret');
		if (null === $apiKey || null === $apiSecret) {
			throw new \RuntimeException('DHL api_key and api_secret are required.');
		}
		$url = $this->baseUrl($credentials).$path;
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
			throw new \RuntimeException('Unsafe DHL URL.');
		}
		$options = [
			'headers' => ['Authorization' => 'Basic '.base64_encode($apiKey.':'.$apiSecret), 'Accept' => 'application/json'],
			'max_redirects' => 0,
			'timeout' => 5.0,
		];
		if (null !== $json) {
			$options['json'] = $json;
		}
		$response = $this->httpClient->request($method, $url, $options);
		$status = $response->getStatusCode();
		$data = $response->toArray(false);
		if ($status >= 400) {
			throw new \RuntimeException('DHL API error: HTTP '.$status);
		}

		return $data;
	}
}

<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingUps\Adapter;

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
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierOAuthTokenProvider;
use iikiti\Extension\EcommerceShippingCarriers\Service\LiveCarrierRateService;
use iikiti\Extension\EcommerceShippingUps\EcommerceShippingUpsBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class UpsAdapter implements ShippingCarrierAdapterInterface, CarrierApiCalculatorInterface
{
	private const PROD_BASE = 'https://onlinetools.ups.com';
	private const SANDBOX_BASE = 'https://wwwcie.ups.com';

	public function __construct(
		private HttpClientInterface $httpClient,
		private CarrierOAuthTokenProvider $tokenProvider,
		private ?LiveCarrierRateService $rateService = null,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingUpsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getCarrierCode(): string
	{
		return 'ups';
	}

	#[\Override]
	public function getDisplayName(): string
	{
		return 'UPS';
	}

	#[\Override]
	public function getCapabilities(): CarrierCapabilities
	{
		return new CarrierCapabilities(true, true, true, true, true, ['pdf', 'zpl']);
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
		$token = $this->token($request->siteId, $credentials);
		$data = $this->request($credentials, 'POST', '/api/rating/v2403/Shop', $token, [
			'RateRequest' => [
				'Shipment' => [
					'Shipper' => [
						'Address' => [
							'PostalCode' => $request->origin->postalCode ?? '',
							'CountryCode' => $request->origin->country,
						],
					],
					'ShipTo' => [
						'Address' => [
							'PostalCode' => $request->destination->postalCode ?? '',
							'CountryCode' => $request->destination->country,
						],
					],
					'Package' => [
						'PackageWeight' => [
							'UnitOfMeasurement' => ['Code' => 'KGS'],
							'Weight' => (string) round($request->parcel->weightGrams / 1000, 2),
						],
					],
				],
			],
		]);

		$rated = $data['RateResponse']['RatedShipment'] ?? [];
		if (isset($rated['Service'])) {
			$rated = [$rated];
		}

		$quotes = [];
		if (is_array($rated)) {
			foreach ($rated as $item) {
				if (!is_array($item)) {
					continue;
				}
				$code = is_string($item['Service']['Code'] ?? null) ? $item['Service']['Code'] : '03';
				$val = (float) ($item['TotalCharges']['MonetaryValue'] ?? 0);
				$currency = is_string($item['TotalCharges']['CurrencyCode'] ?? null) ? strtoupper($item['TotalCharges']['CurrencyCode']) : $request->currencyCode;
				$quotes[] = new CarrierRateQuote(
					serviceCode: 'ups_'.$code,
					label: 'UPS Service '.$code,
					amount: Money::fromMajorFloat(max(0.0, $val), $currency),
				);
			}
		}

		return $quotes;
	}

	#[\Override]
	public function purchaseLabel(CarrierLabelRequest $request, CarrierCredentials $credentials): CarrierLabelResult
	{
		try {
			$token = $this->token($request->siteId, $credentials);
			$data = $this->request($credentials, 'POST', '/api/shipments/v2403/ship', $token, [
				'ShipmentRequest' => [
					'Shipment' => [
						'Shipper' => [
							'Name' => $request->origin->name ?? $request->origin->company ?? 'Shipper',
							'ShipperNumber' => $credentials->getString('account_number', ''),
							'Address' => [
								'AddressLine' => array_values(array_filter([$request->origin->line1, $request->origin->line2], static fn (?string $v): bool => null !== $v && '' !== $v)),
								'City' => $request->origin->city ?? '',
								'StateProvinceCode' => $request->origin->state ?? '',
								'PostalCode' => $request->origin->postalCode ?? '',
								'CountryCode' => $request->origin->country,
							],
						],
						'ShipTo' => [
							'Name' => $request->destination->name ?? 'Recipient',
							'Address' => [
								'AddressLine' => array_values(array_filter([$request->destination->line1, $request->destination->line2], static fn (?string $v): bool => null !== $v && '' !== $v)),
								'City' => $request->destination->city ?? '',
								'StateProvinceCode' => $request->destination->state ?? '',
								'PostalCode' => $request->destination->postalCode ?? '',
								'CountryCode' => $request->destination->country,
							],
						],
						'PaymentInformation' => [
							'ShipmentCharge' => [
								'Type' => '01',
								'BillShipper' => ['AccountNumber' => $credentials->getString('account_number', '')],
							],
						],
						'Service' => ['Code' => preg_replace('/^ups_/', '', $request->serviceCode)],
						'Package' => [
							'Packaging' => ['Code' => '02'],
							'PackageWeight' => [
								'UnitOfMeasurement' => ['Code' => 'KGS'],
								'Weight' => (string) round($request->parcel->weightGrams / 1000, 2),
							],
						],
					],
					'LabelSpecification' => [
						'LabelImageFormat' => ['Code' => strtoupper($request->labelFormat)],
					],
				],
			]);
			$pkg = $data['ShipmentResponse']['ShipmentResults']['PackageResults'] ?? [];
			$b64 = is_string($pkg['ShippingLabel']['GraphicImage'] ?? null) ? $pkg['ShippingLabel']['GraphicImage'] : '';
			$bytes = '' !== $b64 ? base64_decode($b64, true) : false;

			return new CarrierLabelResult(
				success: false !== $bytes && '' !== $bytes,
				externalShipmentId: is_string($data['ShipmentResponse']['ShipmentResults']['ShipmentIdentificationNumber'] ?? null) ? $data['ShipmentResponse']['ShipmentResults']['ShipmentIdentificationNumber'] : null,
				trackingNumber: is_string($pkg['TrackingNumber'] ?? null) ? $pkg['TrackingNumber'] : null,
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
		try {
			$this->request($credentials, 'DELETE', '/api/shipments/v2403/void/cancel/'.rawurlencode($externalShipmentId), $this->token($siteId, $credentials));

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	#[\Override]
	public function fetchTracking(int $siteId, string $trackingNumber, CarrierCredentials $credentials): ?NormalizedTrackingUpdate
	{
		try {
			$data = $this->request($credentials, 'GET', '/api/track/v1/details/'.rawurlencode($trackingNumber), $this->token($siteId, $credentials));
			$status = (string) ($data['trackResponse']['shipment'][0]['package'][0]['currentStatus']['type'] ?? 'I');
			$normalized = match (strtoupper($status)) {
				'D' => 'delivered',
				'X' => 'exception',
				'RS' => 'return_to_sender',
				default => 'in_transit',
			};

			return new NormalizedTrackingUpdate($trackingNumber, $normalized, []);
		} catch (\Throwable) {
			return null;
		}
	}

	#[\Override]
	public function verifyWebhookRequest(Request $request, array $signingSecrets): bool
	{
		// Require HMAC-SHA256 signature over the raw request body (no static Bearer bypass).
		$provided = $request->headers->get('X-Ups-Signature', '');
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
		$raw = is_string($data['status'] ?? null) ? strtoupper($data['status']) : 'I';
		$status = match ($raw) {
			'D', 'DELIVERED' => 'delivered',
			'X', 'EXCEPTION' => 'exception',
			default => 'in_transit',
		};
		$eventId = is_string($data['eventId'] ?? null) ? $data['eventId'] : hash('sha256', $request->getContent());

		return new NormalizedTrackingBatch([
			new NormalizedTrackingEvent($eventId, $data['trackingNumber'], $status, new \DateTimeImmutable(), $raw),
		]);
	}

	private function baseUrl(CarrierCredentials $credentials): string
	{
		return $credentials->isProduction() ? self::PROD_BASE : self::SANDBOX_BASE;
	}

	private function token(int $siteId, CarrierCredentials $credentials): string
	{
		return $this->tokenProvider->getToken(
			$siteId,
			'ups',
			$this->baseUrl($credentials).'/security/v1/oauth/token',
			$credentials,
			useBasicAuth: true,
		);
	}

	/**
	 * @param array<string, mixed>|null $json
	 *
	 * @return array<string, mixed>
	 */
	private function request(CarrierCredentials $credentials, string $method, string $path, string $token, ?array $json = null): array
	{
		$url = $this->baseUrl($credentials).$path;
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
			throw new \RuntimeException('Unsafe UPS URL.');
		}
		$options = [
			'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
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
			throw new \RuntimeException('UPS API error: HTTP '.$status);
		}

		return $data;
	}
}

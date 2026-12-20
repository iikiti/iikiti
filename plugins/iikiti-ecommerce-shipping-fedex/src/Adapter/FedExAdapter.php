<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingFedEx\Adapter;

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
use iikiti\Extension\EcommerceShippingFedEx\EcommerceShippingFedExBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class FedExAdapter implements ShippingCarrierAdapterInterface, CarrierApiCalculatorInterface
{
	private const PROD_BASE = 'https://apis.fedex.com';
	private const SANDBOX_BASE = 'https://apis-sandbox.fedex.com';

	public function __construct(
		private HttpClientInterface $httpClient,
		private CarrierOAuthTokenProvider $tokenProvider,
		private ?LiveCarrierRateService $rateService = null,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingFedExBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getCarrierCode(): string
	{
		return 'fedex';
	}

	#[\Override]
	public function getDisplayName(): string
	{
		return 'FedEx';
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
		$data = $this->request($credentials, 'POST', '/rate/v1/rates/quotes', $token, [
			'accountNumber' => ['value' => $credentials->getString('account_number', '')],
			'requestedShipment' => [
				'shipper' => ['address' => ['postalCode' => $request->origin->postalCode ?? '', 'countryCode' => $request->origin->country]],
				'recipient' => ['address' => ['postalCode' => $request->destination->postalCode ?? '', 'countryCode' => $request->destination->country]],
				'requestedPackageLineItems' => [
					['weight' => ['units' => 'KG', 'value' => round($request->parcel->weightGrams / 1000, 2)]],
				],
			],
		]);

		$quotes = [];
		$details = $data['output']['rateReplyDetails'] ?? [];
		if (is_array($details)) {
			foreach ($details as $detail) {
				if (!is_array($detail)) {
					continue;
				}
				$serviceType = is_string($detail['serviceType'] ?? null) ? $detail['serviceType'] : 'FEDEX_GROUND';
				$serviceName = is_string($detail['serviceName'] ?? null) ? $detail['serviceName'] : $serviceType;
				$rated = $detail['ratedShipmentDetails'][0] ?? [];
				$amount = (float) ($rated['totalNetCharge'] ?? 0);
				$currency = is_string($rated['currency'] ?? null) ? strtoupper($rated['currency']) : $request->currencyCode;
				$quotes[] = new CarrierRateQuote(
					serviceCode: strtolower($serviceType),
					label: $serviceName,
					amount: Money::fromMajorFloat(max(0.0, $amount), $currency),
				);
			}
		}

		return $quotes;
	}

	#[\Override]
	public function purchaseLabel(CarrierLabelRequest $request, CarrierCredentials $credentials): CarrierLabelResult
	{
		try {
			$data = $this->request($credentials, 'POST', '/ship/v1/shipments', $this->token($request->siteId, $credentials), [
				'accountNumber' => ['value' => $credentials->getString('account_number', '')],
				'labelResponseOptions' => 'LABEL',
				'requestedShipment' => [
					'shipper' => [
						'contact' => ['personName' => $request->origin->name ?? 'Shipper', 'phoneNumber' => $request->origin->phone ?? '0000000000'],
						'address' => [
							'streetLines' => array_values(array_filter([$request->origin->line1, $request->origin->line2], static fn (?string $v): bool => null !== $v && '' !== $v)),
							'city' => $request->origin->city ?? '',
							'stateOrProvinceCode' => $request->origin->state ?? '',
							'postalCode' => $request->origin->postalCode ?? '',
							'countryCode' => $request->origin->country,
						],
					],
					'recipients' => [
						[
							'contact' => ['personName' => $request->destination->name ?? 'Recipient', 'phoneNumber' => $request->destination->phone ?? '0000000000'],
							'address' => [
								'streetLines' => array_values(array_filter([$request->destination->line1, $request->destination->line2], static fn (?string $v): bool => null !== $v && '' !== $v)),
								'city' => $request->destination->city ?? '',
								'stateOrProvinceCode' => $request->destination->state ?? '',
								'postalCode' => $request->destination->postalCode ?? '',
								'countryCode' => $request->destination->country,
							],
						],
					],
					'pickupType' => 'USE_SCHEDULED_PICKUP',
					'packagingType' => 'YOUR_PACKAGING',
					'serviceType' => strtoupper($request->serviceCode),
					'requestedPackageLineItems' => [
						[
							'weight' => ['units' => 'KG', 'value' => round($request->parcel->weightGrams / 1000, 2)],
							'dimensions' => [
								'length' => (int) ceil($request->parcel->lengthMm / 10),
								'width' => (int) ceil($request->parcel->widthMm / 10),
								'height' => (int) ceil($request->parcel->heightMm / 10),
								'units' => 'CM',
							],
						],
					],
					'labelSpecification' => ['imageType' => strtoupper($request->labelFormat)],
				],
			]);
			$piece = $data['output']['transactionShipments'][0]['pieceResponses'][0] ?? [];
			$b64 = is_string($piece['packageDocuments'][0]['encodedLabel'] ?? null) ? $piece['packageDocuments'][0]['encodedLabel'] : '';
			$bytes = '' !== $b64 ? base64_decode($b64, true) : false;

			return new CarrierLabelResult(
				success: false !== $bytes && '' !== $bytes,
				externalShipmentId: is_string($piece['trackingNumber'] ?? null) ? $piece['trackingNumber'] : null,
				trackingNumber: is_string($piece['trackingNumber'] ?? null) ? $piece['trackingNumber'] : null,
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
			$this->request($credentials, 'PUT', '/ship/v1/shipments/cancel', $this->token($siteId, $credentials), [
				'accountNumber' => ['value' => $credentials->getString('account_number', '')],
				'trackingNumber' => $externalShipmentId,
			]);

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	#[\Override]
	public function fetchTracking(int $siteId, string $trackingNumber, CarrierCredentials $credentials): ?NormalizedTrackingUpdate
	{
		try {
			$data = $this->request($credentials, 'POST', '/track/v1/trackingnumbers', $this->token($siteId, $credentials), [
				'trackingInfo' => [['trackingNumberInfo' => ['trackingNumber' => $trackingNumber]]],
			]);
			$code = strtoupper((string) ($data['output']['completeTrackResults'][0]['trackResults'][0]['latestStatusDetail']['code'] ?? 'IT'));
			$status = match ($code) {
				'DL' => 'delivered',
				'DE' => 'exception',
				'RS' => 'return_to_sender',
				default => 'in_transit',
			};

			return new NormalizedTrackingUpdate($trackingNumber, $status, []);
		} catch (\Throwable) {
			return null;
		}
	}

	#[\Override]
	public function verifyWebhookRequest(Request $request, array $signingSecrets): bool
	{
		$provided = $request->headers->get('x-fedex-signature', '');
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
		$raw = strtoupper((string) ($data['status'] ?? 'IT'));
		$status = match ($raw) {
			'DL', 'DELIVERED' => 'delivered',
			'DE', 'EXCEPTION' => 'exception',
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
			'fedex',
			$this->baseUrl($credentials).'/oauth/token',
			$credentials,
		);
	}

	/**
	 * @param array<string, mixed> $json
	 *
	 * @return array<string, mixed>
	 */
	private function request(CarrierCredentials $credentials, string $method, string $path, string $token, array $json): array
	{
		$url = $this->baseUrl($credentials).$path;
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
			throw new \RuntimeException('Unsafe FedEx URL.');
		}
		$response = $this->httpClient->request($method, $url, [
			'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
			'json' => $json,
			'max_redirects' => 0,
			'timeout' => 5.0,
		]);
		$status = $response->getStatusCode();
		$data = $response->toArray(false);
		if ($status >= 400) {
			throw new \RuntimeException('FedEx API error: HTTP '.$status);
		}

		return $data;
	}
}
